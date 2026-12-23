<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Controller\LeagueController;
use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\DuelSessionMapper;
use OCA\Learning\Db\LeagueChallenge;
use OCA\Learning\Db\LeagueChallengeMapper;
use OCA\Learning\Db\LeagueResult;
use OCA\Learning\Db\LeagueResultMapper;
use OCA\Learning\Db\LeagueSeason;
use OCA\Learning\Db\LeagueSeasonMapper;
use OCA\Learning\Db\UserTelos;
use OCA\Learning\Db\UserTelosMapper;
use OCA\Learning\Service\CourseModeClosedException;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\LeagueService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The league follows the leaderboard (GitHub #49): learners see the whole name of a peer only with
 * a visible class register profile in a course with the class register on, and nobody's login id;
 * whoever teaches the course does not play; the course switch mode_config.league closes the API.
 */
#[AllowMockObjectsWithoutExpectations]
final class LeaguePrivacyTest extends TestCase {
    private const NAMES = [
        'login-owner' => 'Olga Owner',
        'login-coach' => 'Carl Coach',
        'login-tom' => 'Tom Tester',
        'login-mia' => 'Mia Muster',
        'login-ben' => 'Ben Beispiel',
        '4711' => 'Nora Nummer',
        'demo-one' => 'Demo One',
    ];

    /** Membership row id => [user id, role] */
    private const MEMBERS = [
        101 => ['login-coach', 'instructor'],
        102 => ['login-tom', 'student'],
        103 => ['login-mia', 'student'],
        104 => ['login-ben', 'student'],
        105 => ['4711', 'student'],
        106 => ['demo-one', 'student'],
    ];

    /** @var LeagueChallenge[] */
    private array $challenges = [];
    /** @var LeagueResult[] */
    private array $results = [];
    /** @var LeagueChallenge[] */
    private array $inserted = [];
    private LeagueSeason $season;
    private string $disabled = 'login-nobody';

    protected function setUp(): void {
        $this->season = new LeagueSeason();
        $this->season->setId(3);
        $this->season->setCourseId(7);
        $this->season->setName('Saison 1');
        $this->season->setPoolId(1);
        $this->season->setClPoolId(1);
        $this->season->setStatus('active');
        $this->season->setCreatedBy('login-owner');
    }

    /**
     * @param array<string, string> $visibility user id => class register visibility
     * @param int[] $memberIds membership rows of the course
     */
    private function league(string $viewer, array $modeConfig = [], array $visibility = ['login-mia' => 'course'], array $memberIds = [101, 102, 103, 104, 105, 106]): LeagueService {
        $course = new Course();
        $course->setId(7);
        $course->setInstructorId('login-owner');
        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($course);

        $courses = $this->createMock(CourseService::class);
        $courses->method('findById')->willReturn([
            'id' => 7,
            'is_instructor' => in_array($viewer, ['login-owner', 'login-coach'], true),
            'mode_config' => $modeConfig,
        ]);

        $members = [];
        foreach ($memberIds as $id) {
            $member = new CourseMember();
            $member->setId($id);
            $member->setCourseId(7);
            $member->setUserId(self::MEMBERS[$id][0]);
            $member->setRole(self::MEMBERS[$id][1]);
            $members[] = $member;
        }
        $memberMapper = $this->createMock(CourseMemberMapper::class);
        $memberMapper->method('findByCourse')->willReturn($members);
        $memberMapper->method('findByCourseAndUser')->willReturnCallback(static function (int $courseId, string $uid) use ($members): CourseMember {
            foreach ($members as $member) {
                if ($member->getUserId() === $uid) {
                    return $member;
                }
            }
            throw new DoesNotExistException('no member');
        });

        $seasons = $this->createMock(LeagueSeasonMapper::class);
        $seasons->method('findByCourse')->willReturn([$this->season]);
        $seasons->method('findById')->willReturn($this->season);

        $challengeMapper = $this->createMock(LeagueChallengeMapper::class);
        $challengeMapper->method('findBySeason')->willReturnCallback(fn (): array => [...$this->challenges, ...$this->inserted]);
        $challengeMapper->method('insert')->willReturnCallback(function (LeagueChallenge $challenge): LeagueChallenge {
            $challenge->setId(900 + count($this->inserted));
            $this->inserted[] = $challenge;
            return $challenge;
        });
        $resultMapper = $this->createMock(LeagueResultMapper::class);
        $resultMapper->method('findBySeason')->willReturnCallback(fn (): array => $this->results);

        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturnCallback(function (string $uid): ?IUser {
            if (!isset(self::NAMES[$uid])) {
                return null;
            }
            $user = $this->createMock(IUser::class);
            $user->method('getDisplayName')->willReturn(self::NAMES[$uid]);
            return $user;
        });

        $off = $this->createMock(IUser::class);
        $off->method('getUID')->willReturn($this->disabled);
        $users->method('getDisabledUsers')->willReturn([$off]);

        $telosMapper = $this->createMock(UserTelosMapper::class);
        $telosMapper->method('findByUserIds')->willReturnCallback(static function (array $uids) use ($visibility): array {
            $found = [];
            foreach ($visibility as $uid => $value) {
                if (in_array((string)$uid, $uids, true)) {
                    $telos = new UserTelos();
                    $telos->setUserId((string)$uid);
                    $telos->setVisibility($value);
                    $found[] = $telos;
                }
            }
            return $found;
        });

        $pool = static fn (): FakeQueryBuilder => new FakeQueryBuilder(FakeResult::fromFetch(['name' => 'Pool']));
        return new LeagueService(
            $seasons,
            $challengeMapper,
            $resultMapper,
            $courses,
            $courseMapper,
            $memberMapper,
            $this->createMock(DuelSessionMapper::class),
            new FakeDbConnection([$pool(), $pool(), $pool(), $pool()]),
            $users,
            null,
            $telosMapper
        );
    }

    /** Teachers see how many can play (no teacher, no demo account); learners get no such figure. */
    public function testOnlyTheTeacherSeesHowManyCanPlay(): void {
        $overview = $this->league('login-coach', [], [], [101, 102, 103, 106])->getOverview(7, 'login-coach');
        $this->assertSame([2, 4], [$overview['participant_count'], $overview['config']['min_participants']]);
        $this->disabled = 'login-mia';
        $this->assertSame(1, $this->league('login-coach', [], [], [101, 102, 103, 106])->getOverview(7, 'login-coach')['participant_count'], 'a disabled account cannot play');
        $this->season->setStatus('open');
        try {
            $this->league('login-coach', [], [], [101, 102, 103, 104, 105])->startSeason(7, 3, 'login-coach');
            $this->fail('three who can play are too few');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('At least 4', $e->getMessage());
        }
        $this->assertArrayNotHasKey('participant_count', $this->league('login-tom')->getOverview(7, 'login-tom'));
    }

    /** The open duel must not name whom the standings only show by initials. */
    public function testADuelFollowsTheRuleOfTheStandings(): void {
        $players = ['login-tom', 'login-ben'];
        $short = CourseService::competitionName('login-ben', self::NAMES['login-ben'], 'login-tom', false, false, null);
        $this->assertNotSame(self::NAMES['login-ben'], $short);

        // A league duel knows only its season, a course duel its course, one by code neither.
        foreach ([[null, 3], [7, null], [null, null]] as [$courseId, $seasonId]) {
            $names = $this->league('login-tom')->playerNames($courseId, $seasonId, $players, 'login-tom');
            $this->assertSame(['login-tom' => self::NAMES['login-tom'], 'login-ben' => $short], $names);
        }
        // Visible profile: whole name in the course, initials outside it and with the register off.
        $this->assertSame(self::NAMES['login-mia'], $this->league('login-tom')->playerNames(null, 3, ['login-mia'], 'login-tom')['login-mia']);
        $this->assertNotSame(self::NAMES['login-mia'], $this->league('login-tom')->playerNames(null, null, ['login-mia'], 'login-tom')['login-mia']);
        // Whoever teaches the course sees whole names.
        $this->assertSame(self::NAMES['login-ben'], $this->league('login-coach')->playerNames(7, null, ['login-ben'], 'login-coach')['login-ben']);
    }

    private function challenge(int $id, string $from, string $to, string $stage = 'league', string $status = 'open', ?int $round = null, ?string $winner = null): void {
        $challenge = new LeagueChallenge();
        $challenge->setId($id);
        $challenge->setSeasonId(3);
        $challenge->setStage($stage);
        $challenge->setRoundNumber($round);
        $challenge->setChallengerUid($from);
        $challenge->setOpponentUid($to);
        $challenge->setStatus($status);
        $challenge->setDeadlineAt(time() + 3600);
        $challenge->setWinnerUid($winner);
        $this->challenges[] = $challenge;
    }

    private function addResult(int $challengeId, string $a, string $b): void {
        $result = new LeagueResult();
        $result->setSeasonId(3);
        $result->setChallengeId($challengeId);
        $result->setStage('league');
        $result->setPlayerAUid($a);
        $result->setPlayerBUid($b);
        $result->setScoreA(5);
        $result->setScoreB(2);
        $result->setLeaguePointsA(3);
        $result->setLeaguePointsB(0);
        $this->results[] = $result;
    }

    /** @return array<string, array> display name => row */
    private function byName(array $rows): array {
        return array_column($rows, null, 'display_name');
    }

    private function assertNoLoginId(array $data, string $message = ''): void {
        array_walk_recursive($data, function (mixed $value) use ($message): void {
            // As strings: a numeric login id may turn up as an int.
            $this->assertNotContains((string)$value, array_map('strval', array_keys(self::NAMES)), $message);
        });
        $this->assertStringNotContainsString('_uid', (string)json_encode($data), $message);
    }

    /** A season with every kind of entry: played, open, Champions League with a champion. */
    private function fullSeason(): void {
        $this->addResult(1, 'login-tom', 'login-mia');
        $this->addResult(2, 'login-ben', '4711');
        $this->challenge(11, 'login-ben', 'login-tom');
        $this->challenge(12, 'login-tom', '4711');
        $this->challenge(21, 'login-tom', '4711', 'cl', 'finished', 1, 'login-tom');
        $this->challenge(22, 'login-mia', 'login-ben', 'cl', 'finished', 1, 'login-ben');
        $this->challenge(23, 'login-tom', 'login-ben', 'cl', 'finished', 2, 'login-ben');
    }

    public function testNoLeagueReadHandsOutALoginId(): void {
        $this->fullSeason();
        foreach (['login-tom', '4711', 'login-coach'] as $viewer) {
            $service = $this->league($viewer);
            $this->assertNoLoginId($service->getOverview(7, $viewer), "overview for $viewer");
            $this->assertNoLoginId($service->getTable(7, 3, $viewer), "table for $viewer");
            $this->assertNoLoginId($service->getChampionsLeague(7, 3, $viewer), "champions league for $viewer");
        }
    }

    public function testNamesFollowTheLeaderboardRule(): void {
        $this->fullSeason();
        $overview = $this->league('login-tom')->getOverview(7, 'login-tom');

        $names = array_column($overview['standings'], 'display_name');
        sort($names);
        $this->assertSame(['B. B.', 'Mia Muster', 'N. N.', 'Tom Tester'], $names, 'self and the visible profile in full, private peers as initials');
        $this->assertTrue($this->byName($overview['standings'])['Tom Tester']['is_me']);
        $this->assertFalse($this->byName($overview['standings'])['Mia Muster']['is_me']);
        $this->assertSame('B. B.', $overview['incoming_challenges'][0]['challenger_name']);
        $this->assertSame('N. N.', $overview['outgoing_challenges'][0]['opponent_name']);
        $this->assertSame('B. B.', $overview['cl']['champion_name']);
        $this->assertSame('Tom Tester', $overview['cl']['rounds'][0]['matches'][0]['winner_name']);
        $this->assertContains('Mia Muster', array_column($overview['cl']['qualified_players'], 'display_name'));
        $this->assertNotContains('Ben Beispiel', array_column($overview['cl']['qualified_players'], 'display_name'));
    }

    public function testAVisibleProfileShowsInitialsWithTheClassRegisterOff(): void {
        $names = array_column($this->league('login-tom', ['classbook' => false])->getTable(7, 3, 'login-tom'), 'display_name');
        $this->assertContains('M. M.', $names);
        $this->assertNotContains('Mia Muster', $names);
    }

    public function testTheInstructorSeesWholeNames(): void {
        $names = array_column($this->league('login-coach')->getTable(7, 3, 'login-coach'), 'display_name');
        sort($names);
        $this->assertSame(['Ben Beispiel', 'Mia Muster', 'Nora Nummer', 'Tom Tester'], $names, 'no owner, no teaching member, no demo account');
    }

    public function testWhoeverTeachesTheCourseCannotChallenge(): void {
        foreach ($this->league('login-coach')->getTable(7, 3, 'login-coach') as $row) {
            $this->assertFalse($row['can_challenge']);
            $this->assertSame('locked', $row['pairing_state']);
        }
    }

    public function testThreeLearnersAndTwoTeachersAreTooFewToStart(): void {
        $this->season->setStatus('open');
        $this->expectExceptionMessage('At least 4 participants are required to start a season');
        $this->league('login-owner', [], [], [101, 102, 103, 104])->startSeason(7, 3, 'login-owner');
    }

    public function testASeasonWithOldMatchesAgainstTeachersStaysReadable(): void {
        $this->addResult(1, 'login-tom', 'login-owner');
        $this->challenge(11, 'login-tom', 'login-owner');
        $this->challenge(12, 'login-coach', 'login-tom');
        $this->challenge(13, 'login-gone', 'login-tom');
        $overview = $this->league('login-tom', [], ['login-coach' => 'course'])->getOverview(7, 'login-tom');

        $this->assertCount(4, $overview['standings']);
        $this->assertSame(0, $this->byName($overview['standings'])['Tom Tester']['played'], 'a match against a teacher does not count');
        $this->assertSame('O. O.', $overview['outgoing_challenges'][0]['opponent_name']);
        $incoming = array_column($overview['incoming_challenges'], 'challenger_name');
        sort($incoming);
        $this->assertSame(['Carl Coach', 'L.'], $incoming, 'a deleted account shows the initial of its id, never the id');
        $this->assertNoLoginId($overview);
    }

    public function testAChallengeGoesByTheReferenceOfTheRow(): void {
        $service = $this->league('login-tom');
        $ref = $this->byName($service->getTable(7, 3, 'login-tom'))['N. N.']['participant_ref'];
        $overview = $service->challengeOpponent(7, 3, $ref, 'login-tom');

        $this->assertCount(1, $this->inserted);
        $this->assertSame('login-tom', $this->inserted[0]->getChallengerUid());
        $this->assertSame('4711', $this->inserted[0]->getOpponentUid());
        $this->assertSame('open_outgoing', $this->byName($overview['standings'])['N. N.']['pairing_state']);
        $this->assertNoLoginId($overview);
    }

    /** @return array<string, array{0: string}> */
    public static function refusedReferences(): array {
        return [
            'a login id' => ['login-ben'],
            'a numeric login id' => ['4711'],
            'a teaching member' => ['101'],
            'a demo account' => ['106'],
            'a membership of another course' => ['999'],
        ];
    }

    #[DataProvider('refusedReferences')]
    public function testOnlyReferencesOfParticipantsAreAccepted(string $ref): void {
        $service = $this->league('login-tom');
        $this->expectExceptionMessage('Challenge must stay within the course');
        $service->challengeOpponent(7, 3, $ref, 'login-tom');
    }

    public function testTheOwnReferenceIsRefused(): void {
        $this->expectExceptionMessage('You cannot challenge yourself');
        $this->league('login-tom')->challengeOpponent(7, 3, '102', 'login-tom');
    }

    /** @return array<string, array{0: callable(LeagueController): \OCP\AppFramework\Http\DataResponse}> */
    public static function endpoints(): array {
        return [
            'create' => [static fn (LeagueController $c) => $c->create(7, 1, 1, 'S')],
            'active' => [static fn (LeagueController $c) => $c->active(7)],
            'start' => [static fn (LeagueController $c) => $c->start(7, 3)],
            'finish' => [static fn (LeagueController $c) => $c->finish(7, 3)],
            'challenge' => [static fn (LeagueController $c) => $c->challenge(7, 3, '103')],
            'accept' => [static fn (LeagueController $c) => $c->accept(7, 3, 11)],
            'table' => [static fn (LeagueController $c) => $c->table(7, 3)],
            'cl' => [static fn (LeagueController $c) => $c->cl(7, 3)],
        ];
    }

    /** Same answer as Training, Leitner and the exam when the course switched them off. */
    #[DataProvider('endpoints')]
    public function testTheCourseSwitchClosesEveryEndpointForEveryRole(callable $call): void {
        foreach (['login-tom', 'login-owner'] as $viewer) {
            $logger = $this->createMock(LoggerInterface::class);
            $service = $this->league($viewer, ['league' => false]);
            $response = $call(new LeagueController('learning', $this->createMock(IRequest::class), $service, $viewer, $logger));
            $this->assertSame(403, $response->getStatus());
            $this->assertSame(['error' => 'This learning mode is switched off for your course', 'gate' => 'mode'], $response->getData());
            $this->assertSame([], $this->inserted);
        }
    }

    public function testTheServiceReportsTheSwitchAsAClosedMode(): void {
        $this->expectException(CourseModeClosedException::class);
        $this->league('login-tom', ['league' => false])->getTable(7, 3, 'login-tom');
    }
}
