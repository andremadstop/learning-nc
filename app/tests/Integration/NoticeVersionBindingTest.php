<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Controller\DocumentController;
use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseVideo;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\DocConfirmMapper;
use OCA\Learning\Db\DocOpenMapper;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentNotOpenedException;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeSyncService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCA\Learning\Service\PassCriteriaService;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Service\RoleService;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Course type "notice", the version binding against a real Nextcloud: an open names the version
 * whose evidence copy the download served, a confirmation the version of that open, and a
 * confirmation counts exactly when it names the latest version. Through the real download route,
 * RequiredDocumentService, the sync and the report; no sleep():
 *
 *   1. v1 opened and confirmed: the report says on time, the chip confirmed, no bell is open.
 *   2. v2 published while the v1 confirmation is not older than it: that confirmation no longer
 *      counts and confirming without opening v2 is refused; opened and confirmed, the row names 2.
 *   3. the same bytes saved again in Files and synced: no version, nothing to confirm, no new row.
 *   4. other bytes in Files, not synced: the download still serves v2.
 *
 * The learner's clock is a fake (one confirmation per person, document row and second is the
 * unique index of learning_doc_confirms), everything else runs on real time.
 */
final class NoticeVersionBindingTest extends TestCase {
    private const OWNER = 'ivb-owner';
    private const LEARNER = 'ivb-learner';
    private const V1 = "# Hausordnung\n\nRuhezeit ab 22 Uhr.\n";
    private const V2 = "# Hausordnung\n\nRuhezeit ab 21 Uhr.\n";

    private ?int $courseId = null;
    /** @var list<string> */
    private array $tmpFiles = [];
    /** the learner's clock (opens and confirmations) */
    private int $now = 0;

    protected function setUp(): void {
        $this->cleanUsers();
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $this->assertNotFalse($users->createUser($uid, 'Ivb-' . bin2hex(random_bytes(8)) . '!Aa'));
        }
        $admins = Server::get(IGroupManager::class)->get('admin');
        $this->assertNotNull($admins);
        $owner = $users->get(self::OWNER);
        $this->assertNotNull($owner);
        $admins->addUser($owner); // an instructor

        $course = Server::get(CourseService::class)->create('Hausordnung Versionen', null, null, self::OWNER, CourseService::PROFILE_NOTICE, 10);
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
                    // a table without course_id or already cleaned by the delete
                }
            }
            Server::get(NoticeEvidenceStore::class)->sweepOrphans(0);
        }
        foreach ($this->tmpFiles as $path) {
            @unlink($path);
        }
        $this->cleanUsers();
    }

    public function testOpensAndConfirmationsAreBoundToTheVersion(): void {
        $documents = Server::get(NoticeDocumentService::class);
        $reports = Server::get(NoticeReportService::class);
        $required = $this->requiredDocuments();

        $docId = (int)$documents->upload($this->courseId, self::OWNER, $this->upload('hausordnung.md', self::V1), 'Hausordnung')['document_id'];
        Server::get(NoticeAssignmentService::class)->addAssignees($this->courseId, [self::LEARNER], self::OWNER);
        Server::get(NoticeService::class)->publish($this->courseId, self::OWNER);
        $video = $this->video($reports);

        // 1. v1 opened and confirmed. The confirmation is dated a little ahead of the real clock,
        // so the publication of v2 below is never later than it (the second of a new version).
        $this->now = time() + 2;
        $this->assertSame(self::V1, $this->download($required, $docId));
        $this->assertTrue($required->confirm($video, self::LEARNER)['confirmed']);
        $this->assertSame([1, 1], [$this->confirmations(), $this->lastConfirmedVersionNo()]);
        $this->assertTrue($this->reportSays($reports, 'on_time', 1), 'the report');
        $this->assertSame('confirmed', $reports->learnerSummaries(self::LEARNER, [$this->courseId])[$this->courseId]['notice_state'], 'the chip');
        $this->assertSame([], $reports->openDues($this->courseId, [$this->assignment()]), 'the bells');

        // 2. v2, published not after the v1 confirmation: by time it would still count
        $published = $documents->publishVersion($this->courseId, $docId, self::OWNER, $this->upload('hausordnung.md', self::V2), 'Ruhezeit früher');
        $this->assertSame(2, $published['version']['version_no']);
        $this->assertLessThanOrEqual($this->now, (int)$published['version']['published_at'], 'the confirmation of v1 is not older than v2');
        $this->assertFalse($required->statesForUser($this->course(), [$video], self::LEARNER)[(int)$video->getId()]['confirmed'], 'the v1 confirmation no longer counts');
        $this->assertTrue($this->reportSays($reports, 'open', null), 'the report');
        $this->assertSame('open', $reports->learnerSummaries(self::LEARNER, [$this->courseId])[$this->courseId]['notice_state'], 'the chip');
        $this->assertNotSame([], $reports->openDues($this->courseId, [$this->assignment()]), 'the bells');
        try {
            $required->confirm($video, self::LEARNER);
            $this->fail('confirming without an open of v2 must be refused');
        } catch (DocumentNotOpenedException $e) {
            $this->assertSame(1, $this->confirmations(), 'nothing recorded');
        }
        $this->now++;
        $this->assertSame(self::V2, $this->download($required, $docId));
        $this->assertTrue($required->confirm($video, self::LEARNER)['confirmed']);
        $this->assertSame([2, 2], [$this->confirmations(), $this->lastConfirmedVersionNo()], 'the confirmation names v2');
        $this->assertTrue($this->reportSays($reports, 'on_time', 2), 'the report');

        // 3. the same bytes saved again in Files and synced: no version, nothing to confirm again
        $this->ownerFile($docId)->putContent(self::V2);
        $this->assertSame(0, Server::get(NoticeSyncService::class)->syncNow($this->courseId, self::OWNER)['versions'], 'no new version');
        $this->assertTrue($required->statesForUser($this->course(), [$video], self::LEARNER)[(int)$video->getId()]['confirmed'], 'still confirmed');
        $this->now++;
        $this->assertTrue($required->confirm($video, self::LEARNER)['confirmed'], 'confirming again is a no-op');
        $this->assertSame(2, $this->confirmations(), 'no new confirmation row');
        $this->assertTrue($this->reportSays($reports, 'on_time', 2), 'the report');

        // 4. other bytes in Files, not synced: no version yet, the download still serves v2
        $this->ownerFile($docId)->putContent("# Hausordnung\n\nEntwurf, noch nicht veröffentlicht.\n");
        $this->assertSame(self::V2, $this->download($required, $docId));
        $this->assertTrue($this->reportSays($reports, 'on_time', 2), 'a change in Files is no version until the sync registers it');
    }

    /**
     * Optional constructor arguments: a wiring gap would make every notice download a 500 (the
     * controller never falls back to the file in Files), and RequiredDocumentService without the
     * versions would count nothing.
     */
    public function testTheDownloadAndTheRuleGetTheVersions(): void {
        $controller = Server::get(\OCA\Learning\AppInfo\Application::class)->getContainer()->get(DocumentController::class);
        $this->assertInstanceOf(NoticeVersionMapper::class, (new \ReflectionProperty(DocumentController::class, 'noticeVersions'))->getValue($controller));
        $this->assertInstanceOf(NoticeEvidenceStore::class, (new \ReflectionProperty(DocumentController::class, 'noticeEvidence'))->getValue($controller));
        $this->assertInstanceOf(NoticeVersionMapper::class, (new \ReflectionProperty(RequiredDocumentService::class, 'noticeVersions'))->getValue(Server::get(RequiredDocumentService::class)));
    }

    /** The real service with the learner's clock; the other dependencies from the container. */
    private function requiredDocuments(): RequiredDocumentService {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn (): int => $this->now);
        return new RequiredDocumentService(
            Server::get(DocConfirmMapper::class),
            Server::get(CourseVideoMapper::class),
            Server::get(CourseMapper::class),
            Server::get(DocumentService::class),
            Server::get(PassCriteriaService::class),
            Server::get(AuditService::class),
            $time,
            Server::get(IDBConnection::class),
            Server::get(CourseDocumentMapper::class),
            Server::get(DocOpenMapper::class),
            Server::get(NoticeVersionMapper::class),
        );
    }

    /** The real download route as the learner; returns the bytes served. */
    private function download(RequiredDocumentService $required, int $docId): string {
        $controller = new DocumentController('learning', Server::get(IRequest::class), Server::get(DocumentService::class),
            Server::get(CourseService::class), Server::get(RoleService::class), Server::get(LoggerInterface::class),
            self::LEARNER, $required, Server::get(NoticeVersionMapper::class), Server::get(NoticeEvidenceStore::class));
        $response = $controller->download((int)$this->courseId, $docId);
        if ($response instanceof JSONResponse) {
            $this->fail('download answered ' . $response->getStatus() . ': ' . json_encode($response->getData()));
        }
        $this->assertInstanceOf(ICallbackResponse::class, $response);
        $body = '';
        $output = $this->createMock(IOutput::class);
        $output->method('setOutput')->willReturnCallback(function ($chunk) use (&$body): void {
            $body .= $chunk;
        });
        $response->callback($output);
        $this->assertSame((string)strlen($body), $response->getHeaders()['Content-Length'] ?? null, 'the length of the bytes served');
        return $body;
    }

    /** Whether the instructors' report has the learner's cell in $status, confirming $versionNo. */
    private function reportSays(NoticeReportService $reports, string $status, ?int $versionNo): bool {
        $cell = $reports->build((int)$this->courseId, self::OWNER)['rows'][0]['documents'][0];
        $this->assertSame([$status, $versionNo], [$cell['status'], $cell['confirmed_version_no']]);
        return true;
    }

    private function video(NoticeReportService $reports): CourseVideo {
        $contentId = (int)$reports->forLearner((int)$this->courseId, self::LEARNER)['documents'][0]['content_id'];
        return Server::get(CourseVideoMapper::class)->findById($contentId);
    }

    private function course(): \OCA\Learning\Db\Course {
        return Server::get(CourseMapper::class)->findById((int)$this->courseId);
    }

    private function assignment(): \OCA\Learning\Db\NoticeAssignment {
        return Server::get(NoticeAssignmentMapper::class)->findByCourseAndUser((int)$this->courseId, self::LEARNER);
    }

    private function confirmations(): int {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select($qb->func()->count('*'))->from('learning_doc_confirms')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count;
    }

    private function lastConfirmedVersionNo(): ?int {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select('notice_version_no')->from('learning_doc_confirms')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)))
            ->orderBy('confirmed_at', 'DESC')
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $no = $result->fetchOne();
        $result->closeCursor();
        return $no === false || $no === null ? null : (int)$no;
    }

    /** The document's file in the owner's notice folder, by its path. */
    private function ownerFile(int $docId): File {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select('file_name')->from('learning_course_documents')->where($qb->expr()->eq('id', $qb->createNamedParameter($docId)));
        $result = $qb->executeQuery();
        $name = (string)$result->fetchOne();
        $result->closeCursor();
        $node = Server::get(IRootFolder::class)->getUserFolder(self::OWNER)->get(NoticeDocumentService::folderPath($this->course()) . '/' . $name);
        $this->assertInstanceOf(File::class, $node);
        return $node;
    }

    private function upload(string $name, string $content): NoticeUpload {
        $path = tempnam(sys_get_temp_dir(), 'ivb');
        $this->assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;
        return new NoticeUpload($name, $path);
    }

    private function cleanUsers(): void {
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $users->get($uid)?->delete();
        }
    }
}
