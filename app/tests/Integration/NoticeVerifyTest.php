<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Command\NoticeVerifyCommand;
use OCA\Learning\Controller\DocumentController;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\DocConfirmMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCA\Learning\Service\ReportPerson;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Service\RoleService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * occ learning:notices:verify against a real Nextcloud and the real audit chain. A notice that
 * went through the whole path (upload, assign, publish, open, confirm, new version, removed)
 * verifies clean. Then one fault at a time is put in and taken out again, each must turn the
 * command red: a round's due date moved by one second, an evidence copy with other bytes, a
 * confirmation nobody logged. A file edited in Files and not yet registered is only a warning.
 */
final class NoticeVerifyTest extends TestCase {
    private const OWNER = 'iwp9-owner';
    private const LEARNER = 'iwp9-learner';
    private const V1 = "# Hausordnung\n\nRuhezeit ab 22 Uhr.\n";
    private const V2 = "# Hausordnung\n\nRuhezeit ab 21 Uhr.\n";

    private ?int $courseId = null;
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void {
        $this->cleanUsers();
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $this->assertNotFalse($users->createUser($uid, 'Iwp9-' . bin2hex(random_bytes(8)) . '!Aa'));
        }
        $admins = Server::get(IGroupManager::class)->get('admin');
        $this->assertNotNull($admins);
        $owner = $users->get(self::OWNER);
        $this->assertNotNull($owner);
        $admins->addUser($owner);
        $course = Server::get(CourseService::class)->create('Hausordnung WP9', null, null, self::OWNER, CourseService::PROFILE_NOTICE, 10);
        $this->courseId = (int)$course->getId();
    }

    protected function tearDown(): void {
        if ($this->courseId !== null) {
            try {
                Server::get(CourseService::class)->delete($this->courseId, self::OWNER);
            } catch (\Throwable $e) {
                // already deleted
            }
            $db = Server::get(IDBConnection::class);
            foreach (['learning_doc_opens', 'learning_doc_confirms', 'learning_notice_dues', 'learning_notice_assign'] as $table) {
                try {
                    $qb = $db->getQueryBuilder();
                    $qb->delete($table)->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId)))->executeStatement();
                } catch (\Throwable $e) {
                    // already cleaned by the delete
                }
            }
            Server::get(NoticeEvidenceStore::class)->sweepOrphans(0);
        }
        foreach ($this->tmpFiles as $path) {
            @unlink($path);
        }
        $this->cleanUsers();
    }

    public function testAWholeNoticeVerifiesAndEachFaultTurnsItRed(): void {
        $documents = Server::get(NoticeDocumentService::class);
        $assignments = Server::get(NoticeAssignmentService::class);
        $reports = Server::get(NoticeReportService::class);
        $courseId = (int)$this->courseId;

        $docId = (int)$documents->upload($courseId, self::OWNER, $this->upload('hausordnung.md', self::V1), 'Hausordnung')['document_id'];
        $assignments->addAssignees($courseId, [self::LEARNER], self::OWNER);
        Server::get(NoticeService::class)->publish($courseId, self::OWNER);
        $contentId = (int)$reports->forLearner($courseId, self::LEARNER)['documents'][0]['content_id'];
        $video = Server::get(CourseVideoMapper::class)->findById($contentId);
        $this->assertSame(200, $this->download(self::LEARNER, $docId));
        $this->assertTrue(Server::get(RequiredDocumentService::class)->confirm($video, self::LEARNER)['confirmed']);
        sleep(1); // confirm_after is second-granular
        $documents->publishVersion($courseId, $docId, self::OWNER, $this->upload('hausordnung.md', self::V2), 'Ruhezeit früher');
        $assignments->removeAssignee($courseId, ReportPerson::memberRef(self::LEARNER), self::OWNER);

        $clean = $this->verify();
        $this->assertSame(Command::SUCCESS, $clean['exit'], implode("\n", $clean['json']['failures']));
        $this->assertSame([], $clean['json']['warnings']);
        $this->assertSame(['periods' => 1, 'rounds' => 2, 'confirmations' => 1, 'versions' => 2], array_intersect_key($clean['json']['counts'], array_flip(['periods', 'rounds', 'confirmations', 'versions'])));

        // 1. a round's due date moved by one second
        $dueId = $this->firstDueId();
        $this->shiftDue($dueId, 1);
        $red = $this->verify();
        $this->assertSame(Command::FAILURE, $red['exit']);
        $this->assertCount(1, $red['json']['failures']);
        $this->assertStringContainsString('recomputed from its snapshot', $red['json']['failures'][0]);
        $this->shiftDue($dueId, -1);
        $this->assertSame(Command::SUCCESS, $this->verify()['exit']);

        // 2. the evidence copy of version 1 with other bytes
        $evidence = Server::get(NoticeEvidenceStore::class);
        $this->putEvidence($evidence, hash('sha256', self::V1), self::V1 . 'x');
        $red = $this->verify();
        $this->assertSame(Command::FAILURE, $red['exit']);
        $this->assertSame(['Document ' . $docId . ' version 1: the evidence copy does not have the recorded sha256'], $red['json']['failures']);
        $this->putEvidence($evidence, hash('sha256', self::V1), self::V1);
        $this->assertSame(Command::SUCCESS, $this->verify()['exit']);

        // 3. a confirmation nobody logged
        Server::get(DocConfirmMapper::class)->insert(self::LEARNER, $contentId, $courseId, time() + 5, 'forged', $docId);
        $red = $this->verify();
        $this->assertSame(Command::FAILURE, $red['exit']);
        $this->assertCount(1, $red['json']['failures']);
        $this->assertStringContainsString('course.video.completed', $red['json']['failures'][0]);
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->delete('learning_doc_confirms')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('doc_version', $qb->createNamedParameter('forged')))
            ->executeStatement();
        $this->assertSame(Command::SUCCESS, $this->verify()['exit']);

        // 4. edited in Files, the sync job has not seen it yet: a warning, not a mismatch
        $this->ownerFile($docId)->putContent(self::V2 . "\nNachtrag.\n");
        $edited = $this->verify();
        $this->assertSame(Command::SUCCESS, $edited['exit'], implode("\n", $edited['json']['failures']));
        $this->assertCount(1, $edited['json']['warnings']);
        $this->assertStringContainsString('was changed after this version', $edited['json']['warnings'][0]);

        // a normal course is refused
        $course = Server::get(CourseService::class)->create('Kein Aushang WP9', null, null, self::OWNER);
        try {
            $tester = new CommandTester(Server::get(NoticeVerifyCommand::class));
            $this->assertSame(Command::INVALID, $tester->execute(['courseId' => (string)$course->getId()]));
        } finally {
            Server::get(CourseService::class)->delete((int)$course->getId(), self::OWNER);
        }
    }

    /** @return array{exit: int, json: array<string, mixed>} */
    private function verify(): array {
        $tester = new CommandTester(Server::get(NoticeVerifyCommand::class));
        $exit = $tester->execute(['courseId' => (string)$this->courseId, '--json' => true]);
        $json = json_decode($tester->getDisplay(), true);
        $this->assertIsArray($json, $tester->getDisplay());
        return ['exit' => $exit, 'json' => $json];
    }

    private function firstDueId(): int {
        $db = Server::get(IDBConnection::class);
        $qb = $db->getQueryBuilder();
        $qb->select('id')->from('learning_notice_dues')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter((int)$this->courseId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(1);
        $id = $qb->executeQuery()->fetchOne();
        $this->assertNotFalse($id);
        return (int)$id;
    }

    private function shiftDue(int $dueId, int $seconds): void {
        $db = Server::get(IDBConnection::class);
        $qb = $db->getQueryBuilder();
        $qb->select('due_at')->from('learning_notice_dues')->where($qb->expr()->eq('id', $qb->createNamedParameter($dueId, IQueryBuilder::PARAM_INT)));
        $dueAt = (int)$qb->executeQuery()->fetchOne();
        $up = $db->getQueryBuilder();
        $up->update('learning_notice_dues')
            ->set('due_at', $up->createNamedParameter($dueAt + $seconds, IQueryBuilder::PARAM_INT))
            ->where($up->expr()->eq('id', $up->createNamedParameter($dueId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /** Replaces the stored copy (put() replaces a copy of another size). */
    private function putEvidence(NoticeEvidenceStore $evidence, string $sha, string $bytes): void {
        $stream = fopen('php://memory', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, $bytes);
        rewind($stream);
        $evidence->put((int)$this->courseId, $sha, $stream, strlen($bytes));
        if (is_resource($stream)) {
            fclose($stream); // the storage may already have closed it
        }
    }

    private function ownerFile(int $docId): File {
        $course = Server::get(CourseMapper::class)->findById((int)$this->courseId);
        [, $file] = Server::get(DocumentService::class)->resolveMaterialFile($course, $docId);
        return $file;
    }

    private function upload(string $name, string $content): NoticeUpload {
        $path = tempnam(sys_get_temp_dir(), 'iwp9');
        $this->assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;
        return new NoticeUpload($name, $path);
    }

    private function download(string $uid, int $docId): int {
        $controller = new DocumentController('learning', Server::get(IRequest::class), Server::get(DocumentService::class),
            Server::get(CourseService::class), Server::get(RoleService::class), Server::get(LoggerInterface::class),
            $uid, Server::get(RequiredDocumentService::class), Server::get(NoticeVersionMapper::class), Server::get(NoticeEvidenceStore::class));
        $response = $controller->download((int)$this->courseId, $docId);
        if ($response instanceof JSONResponse) {
            $this->fail('download answered ' . $response->getStatus() . ': ' . json_encode($response->getData()));
        }
        return $response->getStatus();
    }

    private function cleanUsers(): void {
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $users->get($uid)?->delete();
        }
    }
}
