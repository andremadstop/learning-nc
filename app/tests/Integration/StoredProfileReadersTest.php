<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Controller\ClassbookController;
use OCA\Learning\Service\ClassbookService;
use OCA\Learning\Service\DataExportService;
use OCA\Learning\Service\TelosService;
use OCP\AppFramework\App;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The short bio and the learning profile are stored encrypted. Every reader outside TelosService
 * (class register, vCard, own-data export) has to show the text the learner wrote.
 */
final class StoredProfileReadersTest extends TestCase {
    private const LEARNER = 'profile-reader-learner';
    private const TEACHER = 'profile-reader-teacher';
    private const BIO = 'Ich helfe gern bei Subnetting';
    private const GOALS = ['learning_goal' => 'Prüfung im März'];

    private IDBConnection $db;
    private int $courseId;

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $this->cleanUp();
        foreach ([self::LEARNER, self::TEACHER] as $uid) {
            $this->assertNotFalse(Server::get(IUserManager::class)->createUser($uid, 'Profile-' . bin2hex(random_bytes(8)) . '!Aa'));
        }
        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_courses')->values([
            'title' => $qb->createNamedParameter('Profile readers'),
            'instructor_id' => $qb->createNamedParameter(self::TEACHER),
            'status' => $qb->createNamedParameter('active'),
            'created_at' => $qb->createNamedParameter($now),
            'updated_at' => $qb->createNamedParameter($now),
        ])->executeStatement();
        $this->courseId = $qb->getLastInsertId();
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_course_members')->values([
            'course_id' => $qb->createNamedParameter($this->courseId),
            'user_id' => $qb->createNamedParameter(self::LEARNER),
            'role' => $qb->createNamedParameter('student'),
            'enrolled_at' => $qb->createNamedParameter($now),
        ])->executeStatement();
        Server::get(TelosService::class)->saveTelos(self::LEARNER, self::GOALS, ['bio' => self::BIO, 'visibility' => 'course']);
    }

    protected function tearDown(): void {
        $this->cleanUp();
    }

    public function testTheStoredTextIsEncrypted(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('bio', 'telos_json')->from('learning_user_telos')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)));
        $row = $qb->executeQuery()->fetch();
        $this->assertStringNotContainsString(self::BIO, (string)$row['bio']);
        $this->assertStringNotContainsString('learning_goal', (string)$row['telos_json']);
    }

    public function testTheClassRegisterShowsTheBio(): void {
        $this->assertSame(self::BIO, $this->bioInRegister());
    }

    /** A co-instructor is always listed, but a private profile stays with its owner. */
    public function testAPrivateInstructorProfileIsNotShownToOthers(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_course_members')->values([
            'course_id' => $qb->createNamedParameter($this->courseId),
            'user_id' => $qb->createNamedParameter(self::TEACHER),
            'role' => $qb->createNamedParameter('instructor'),
            'enrolled_at' => $qb->createNamedParameter(time()),
        ])->executeStatement();
        Server::get(IUserManager::class)->get(self::TEACHER)?->updateLastLoginTimestamp();
        $extra = ['bio' => 'Nur für mich', 'help_offer' => ['Netzwerke'], 'help_wanted' => ['Linux']];
        $row = function (string $viewer): array {
            return array_column(Server::get(ClassbookService::class)->getClassbook($this->courseId, $viewer)['profiles'], null, 'user_id')[self::TEACHER];
        };

        Server::get(TelosService::class)->saveTelos(self::TEACHER, self::GOALS, $extra + ['visibility' => 'private']);
        $seen = $row(self::LEARNER);
        $this->assertSame('instructor', $seen['role'], 'still listed');
        $this->assertSame([null, [], [], null], [$seen['bio'], $seen['help_offer'], $seen['help_wanted'], $seen['superpower']]);
        $this->assertFalse($seen['is_online']);
        $this->assertArrayNotHasKey('level', $seen);
        $this->assertArrayNotHasKey('xp', $seen);
        $this->assertSame('Nur für mich', $row(self::TEACHER)['bio'], 'the owner sees it');

        Server::get(TelosService::class)->saveTelos(self::TEACHER, self::GOALS, $extra + ['visibility' => 'course']);
        $seen = $row(self::LEARNER);
        $this->assertSame('Nur für mich', $seen['bio']);
        $this->assertTrue($seen['is_online'], 'a shared profile keeps the rest');
    }

    public function testTheVcardCarriesTheBio(): void {
        $this->assertStringContainsString('NOTE:' . self::BIO . "\r\n", $this->vcard());
    }

    public function testTheOwnDataExportIsReadable(): void {
        $profile = json_encode(Server::get(DataExportService::class)->exportForUser(self::LEARNER), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"bio":"' . self::BIO . '"', $profile);
        $this->assertStringContainsString('"telos":' . json_encode(self::GOALS, JSON_UNESCAPED_UNICODE), $profile);
    }

    /** Rows from before the encryption hold plain text; they stay readable. */
    public function testRowsFromBeforeTheEncryptionStayReadable(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_user_telos')
            ->set('bio', $qb->createNamedParameter(self::BIO))
            ->set('telos_json', $qb->createNamedParameter(json_encode(self::GOALS)))
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)))
            ->executeStatement();
        $this->assertSame(self::BIO, $this->bioInRegister());
        $this->assertStringContainsString('NOTE:' . self::BIO, $this->vcard());
        $this->testTheOwnDataExportIsReadable();
    }

    private function bioInRegister(): ?string {
        $profiles = Server::get(ClassbookService::class)->getClassbook($this->courseId, self::LEARNER)['profiles'];
        return array_column($profiles, 'bio', 'user_id')[self::LEARNER];
    }

    private function vcard(): string {
        $controller = (new App('learning'))->getContainer()->get(ClassbookController::class);
        (new \ReflectionProperty($controller, 'userId'))->setValue($controller, self::LEARNER);
        $response = $controller->exportVcard($this->courseId);
        $this->assertInstanceOf(DataDownloadResponse::class, $response);
        return $response->render();
    }

    private function cleanUp(): void {
        foreach (['learning_user_telos' => 'user_id', 'learning_course_members' => 'user_id'] as $table => $column) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::LEARNER, self::TEACHER], IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_courses')->where($qb->expr()->eq('instructor_id', $qb->createNamedParameter(self::TEACHER)))->executeStatement();
        foreach ([self::LEARNER, self::TEACHER] as $uid) {
            Server::get(IUserManager::class)->get($uid)?->delete();
        }
    }
}
