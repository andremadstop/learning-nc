<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\UserTelos;
use OCA\Learning\Db\UserTelosMapper;
use OCA\Learning\Service\EncryptionService;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\Llm\ConnectionStore;
use OCA\Learning\Service\Llm\ConsentService;
use OCA\Learning\Service\Llm\LlmConnection;
use OCA\Learning\Service\TelosService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

#[AllowMockObjectsWithoutExpectations]
class TelosServiceTest extends TestCase {
    private TelosService $service;
    /** @var UserTelosMapper&\PHPUnit\Framework\MockObject\MockObject */
    private $mapper;
    /** @var EncryptionService&\PHPUnit\Framework\MockObject\MockObject */
    private $encryption;
    /** @var ConsentService&\PHPUnit\Framework\MockObject\MockObject */
    private $consent;
    /** @var ConnectionStore&\PHPUnit\Framework\MockObject\MockObject */
    private $connectionStore;

    protected function setUp(): void {
        $this->mapper = $this->createMock(UserTelosMapper::class);
        $gemini = $this->createMock(GeminiService::class);
        $logger = $this->createMock(LoggerInterface::class);
        $db = new FakeDbConnection();
        $userManager = $this->createMock(\OCP\IUserManager::class);
        $this->encryption = $this->createMock(EncryptionService::class);
        $this->consent = $this->createMock(ConsentService::class);
        $this->connectionStore = $this->createMock(ConnectionStore::class);

        $this->service = new TelosService(
            $this->mapper,
            $gemini,
            $logger,
            $db,
            $userManager,
            $this->encryption,
            $this->consent,
            $this->connectionStore
        );
    }

    public function testSaveTelosEncryptsBioAndTelosJson(): void {
        // No existing entity — new insert
        $this->mapper->method('findByUserIdOrNull')->willReturn(null);

        $insertedEntity = new UserTelos();
        $insertedEntity->setId(1);
        $this->mapper->method('insert')->willReturnCallback(function (UserTelos $e) use ($insertedEntity) {
            // Copy fields to our return entity
            $insertedEntity->setUserId($e->getUserId());
            $insertedEntity->setTelosJson($e->getTelosJson());
            $insertedEntity->setBio($e->getBio());
            $insertedEntity->setOnboardingCompleted($e->getOnboardingCompleted());
            return $insertedEntity;
        });

        // Track encrypt calls
        $encryptCalls = [];
        $this->encryption->method('encrypt')
            ->willReturnCallback(function (?string $val) use (&$encryptCalls) {
                $encryptCalls[] = $val;
                return $val !== null ? 'enc_' . $val : null;
            });

        // decrypt for entityToArray return
        $this->encryption->method('decrypt')
            ->willReturnCallback(function (?string $val) {
                if ($val === null) {
                    return null;
                }
                return str_starts_with($val, 'enc_') ? substr($val, 4) : $val;
            });

        $telosData = ['role' => 'student', 'target_cert' => 'CompTIA N+'];
        $this->service->saveTelos('user1', $telosData, ['bio' => 'My bio text']);

        // Verify encrypt was called with the telos JSON string
        $telosJson = json_encode($telosData, JSON_UNESCAPED_UNICODE);
        $this->assertContains($telosJson, $encryptCalls, 'encrypt() must be called with telos JSON string');

        // Verify encrypt was called with bio
        $this->assertContains('My bio text', $encryptCalls, 'encrypt() must be called with bio');
    }

    public function testSaveTelosDoesNotEncryptHelpOfferOrHelpWanted(): void {
        $this->mapper->method('findByUserIdOrNull')->willReturn(null);

        $insertedEntity = new UserTelos();
        $insertedEntity->setId(1);
        $this->mapper->method('insert')->willReturnCallback(function (UserTelos $e) use ($insertedEntity) {
            $insertedEntity->setUserId($e->getUserId());
            $insertedEntity->setTelosJson($e->getTelosJson());
            $insertedEntity->setHelpOffer($e->getHelpOffer());
            $insertedEntity->setHelpWanted($e->getHelpWanted());
            $insertedEntity->setOnboardingCompleted($e->getOnboardingCompleted());
            return $insertedEntity;
        });

        $encryptCalls = [];
        $this->encryption->method('encrypt')
            ->willReturnCallback(function (?string $val) use (&$encryptCalls) {
                $encryptCalls[] = $val;
                return $val !== null ? 'enc_' . $val : null;
            });
        $this->encryption->method('decrypt')
            ->willReturnCallback(fn(?string $v) => $v !== null && str_starts_with($v, 'enc_') ? substr($v, 4) : $v);

        $helpOffer = json_encode(['networking', 'linux'], JSON_UNESCAPED_UNICODE);
        $helpWanted = json_encode(['security'], JSON_UNESCAPED_UNICODE);

        $this->service->saveTelos('user1', ['role' => 'test'], [
            'help_offer' => ['networking', 'linux'],
            'help_wanted' => ['security'],
        ]);

        // help_offer and help_wanted JSON strings should NOT appear in encrypt calls
        $this->assertNotContains($helpOffer, $encryptCalls, 'encrypt() must NOT be called with help_offer');
        $this->assertNotContains($helpWanted, $encryptCalls, 'encrypt() must NOT be called with help_wanted');
    }

    public function testGetTelosDecryptsBioAndTelosJson(): void {
        $entity = new UserTelos();
        $entity->setId(1);
        $entity->setUserId('user1');
        $entity->setTelosJson('encrypted_telos');
        $entity->setBio('encrypted_bio');
        $entity->setVisibility('course');
        $entity->setOnboardingCompleted(true);
        $entity->setCreatedAt(1000);
        $entity->setUpdatedAt(2000);

        $this->mapper->expects($this->atLeastOnce())->method('findByUserIdOrNull')->with('user1')->willReturn($entity);

        $decryptCalls = [];
        $this->encryption->method('decrypt')
            ->willReturnCallback(function (?string $val) use (&$decryptCalls) {
                $decryptCalls[] = $val;
                if ($val === 'encrypted_bio') {
                    return 'My bio';
                }
                if ($val === 'encrypted_telos') {
                    return json_encode(['role' => 'developer'], JSON_UNESCAPED_UNICODE);
                }
                return $val;
            });

        $result = $this->service->getTelos('user1');

        $this->assertNotNull($result);
        $this->assertSame('My bio', $result['bio']);
        $this->assertSame(['role' => 'developer'], $result['telos']);

        // Verify decrypt was called for bio and telos_json
        $this->assertContains('encrypted_bio', $decryptCalls, 'decrypt() must be called with encrypted bio');
        $this->assertContains('encrypted_telos', $decryptCalls, 'decrypt() must be called with encrypted telos_json');
    }

    /**
     * 5.7.0 Task B1: hasAiConsent() is the consent check every 5.5/5.6 caller still uses. It now
     * asks ConsentService for the recipient of the current connection snapshot (spec 3.3); a
     * stored version alone no longer counts.
     */
    public function testHasAiConsentDelegatesToConsentServiceWithTheCurrentConnection(): void {
        $connection = ConnectionStore::legacyGemini(true);
        $this->connectionStore->expects($this->once())->method('load')->willReturn($connection);
        $this->consent->expects($this->once())->method('isValidFor')
            ->with('alice', $this->identicalTo($connection))->willReturn(true);

        $this->assertTrue($this->service->hasAiConsent('alice'));
    }

    public function testHasAiConsentIsFalseWhenConsentServiceSaysSo(): void {
        $this->connectionStore->method('load')->willReturn(LlmConnection::fromArray(['provider' => 'disabled']));
        $this->consent->method('isValidFor')->willReturn(false);
        // The stored version alone must not count any more.
        $entity = new UserTelos();
        $entity->setAiConsentVersion('3.0');
        $this->mapper->method('findByUserIdOrNull')->willReturn($entity);

        $this->assertFalse($this->service->hasAiConsent('alice'));
    }

    private function profile(string $uid, string $visibility, string $cert): UserTelos {
        $entity = new UserTelos();
        $entity->setUserId($uid);
        $entity->setVisibility($visibility);
        $entity->setOnboardingCompleted(true);
        $entity->setTelosJson(json_encode([
            'experience_level' => 'beginner',
            'target_cert' => $cert,
            'hours_per_week' => 5,
            'target_date' => date('Y-m-d', time() + 30 * 86400),
        ]));
        return $entity;
    }

    /**
     * Audit #57: 'private' promises "only VirtuProf uses your profile", yet the instructor's class
     * view listed the student's target certificate and exam date by user id.
     */
    public function testCourseAggregateLeavesPrivateProfilesOut(): void {
        $this->mapper->method('findByUserIds')->willReturn([
            $this->profile('open', 'course', 'Network+'),
            $this->profile('hidden', 'private', 'Security+'),
        ]);
        $this->encryption->method('decrypt')->willReturnArgument(0);

        $aggregate = $this->service->aggregateForCourse(['open', 'hidden']);

        $this->assertSame(['open'], array_column($aggregate['upcoming_exams'], 'user_id'));
        $this->assertSame(['Network+' => 1], $aggregate['target_certs']);
        $this->assertSame(['beginner' => 1], $aggregate['experience_levels']);
        $this->assertSame(2, $aggregate['onboarded'], 'onboarding is app state, not profile content');
        $this->assertSame(2, $aggregate['total']);
    }

    /**
     * Tester finding 220: the course owner has no member row. They saw matching members, but no
     * member ever saw them.
     */
    public function testCourseBuddiesIncludeTheOwner(): void {
        $buddies = $this->buddiesOf('tom', ['anna'], 'karla', 'course');
        $this->assertSame(['karla'], array_column($buddies['can_help_me'], 'user_id'));
        $this->assertSame(['karla'], array_column($buddies['i_can_help'], 'user_id'));
        $this->assertSame(['Handover'], $buddies['can_help_me'][0]['topics']);
    }

    public function testCourseBuddiesIncludeTheOwnerOfACourseWithoutOtherMembers(): void {
        $this->assertCount(1, $this->buddiesOf('tom', [], 'karla', 'course')['can_help_me']);
    }

    public function testCourseBuddiesLeaveAPrivateOwnerOut(): void {
        $this->assertSame(
            ['can_help_me' => [], 'i_can_help' => []],
            $this->buddiesOf('tom', ['anna'], 'karla', 'private')
        );
    }

    public function testTheOwnerIsNoBuddyOfTheirOwn(): void {
        $this->assertSame(['can_help_me' => [], 'i_can_help' => []], $this->buddiesOf('karla', [], 'karla', 'course'));
    }

    /**
     * Tom looks for "Handover" and offers "Workshop", Karla the other way round.
     *
     * @param string[] $otherMembers
     * @return array{can_help_me: list<array<string, mixed>>, i_can_help: list<array<string, mixed>>}
     */
    private function buddiesOf(string $userId, array $otherMembers, string $ownerId, string $ownerVisibility): array {
        $profiles = [];
        foreach (['tom' => ['Workshop', 'Handover', 'course'], 'karla' => ['Handover', 'Workshop', $ownerVisibility]] as $uid => [$offer, $wanted, $visibility]) {
            $profile = $this->profile($uid, $visibility, '');
            $profile->setHelpOffer(json_encode([$offer]));
            $profile->setHelpWanted(json_encode([$wanted]));
            $profiles[$uid] = $profile;
        }
        $mapper = $this->createMock(UserTelosMapper::class);
        $mapper->method('findByUserIdOrNull')->willReturnCallback(static fn (string $uid) => $profiles[$uid] ?? null);
        $mapper->method('findByUserIds')->willReturnCallback(
            static fn (array $uids): array => array_values(array_intersect_key($profiles, array_flip($uids)))
        );
        $service = new TelosService(
            $mapper,
            $this->createMock(GeminiService::class),
            $this->createMock(LoggerInterface::class),
            new FakeDbConnection([
                new FakeQueryBuilder(new FakeResult(array_map(static fn (string $uid): array => ['user_id' => $uid], $otherMembers))),
                new FakeQueryBuilder(FakeResult::fromFetch(['instructor_id' => $ownerId])),
            ]),
            $this->createMock(\OCP\IUserManager::class),
            $this->encryption,
            $this->consent,
            $this->connectionStore
        );
        return $service->getCourseBuddies($userId, 5);
    }
}
