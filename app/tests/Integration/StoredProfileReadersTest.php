<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Controller\ClassbookController;
use OCA\Learning\Service\ClassbookService;
use OCA\Learning\Service\DataExportService;
use OCA\Learning\Service\TelosService;
use OCP\AppFramework\App;
use OCP\AppFramework\Http\DataDownloadResponse;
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
            $qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter(self::LEARNER)))->executeStatement();
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_courses')->where($qb->expr()->eq('instructor_id', $qb->createNamedParameter(self::TEACHER)))->executeStatement();
        foreach ([self::LEARNER, self::TEACHER] as $uid) {
            Server::get(IUserManager::class)->get($uid)?->delete();
        }
    }
}
