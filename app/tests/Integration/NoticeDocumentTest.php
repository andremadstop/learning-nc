<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\BackgroundJob\ConsistencyCheckJob;
use OCA\Learning\Controller\DocumentController;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\DocOpenMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeSyncService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Service\RoleService;
use OCP\AppFramework\Http\JSONResponse;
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
 * Course type "notice", WP2, against a real Nextcloud (files, app data, PostgreSQL/MariaDB):
 * an upload lands in the owner's notice folder with version 1 and its write-once evidence copy;
 * a new version replaces the content of the same file (same file id), gets its own evidence copy,
 * and a learner's download afterwards records the open of the NEW version (its number), so an
 * open of version 1 no longer counts. The same bytes again are refused. A deleted notice loses its evidence
 * folder at the next sweep.
 */
final class NoticeDocumentTest extends TestCase {
    private const OWNER = 'iwp2-owner';
    private const LEARNER = 'iwp2-learner';

    private ?int $courseId = null;
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void {
        $this->cleanUsers();
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $this->assertNotFalse($users->createUser($uid, 'Iwp2-' . bin2hex(random_bytes(8)) . '!Aa'));
        }
        $admins = Server::get(IGroupManager::class)->get('admin');
        $this->assertNotNull($admins);
        $owner = $users->get(self::OWNER);
        $this->assertNotNull($owner);
        $admins->addUser($owner); // an instructor

        $course = Server::get(CourseService::class)->create('Hausordnung WP2', null, null, self::OWNER, CourseService::PROFILE_NOTICE, 10);
        $this->courseId = (int)$course->getId();
        $member = new CourseMember();
        $member->setCourseId($this->courseId);
        $member->setUserId(self::LEARNER);
        $member->setRole('student');
        $member->setEnrolledAt(time());
        Server::get(CourseMemberMapper::class)->insert($member);
    }

    protected function tearDown(): void {
        if ($this->courseId !== null) {
            try {
                Server::get(CourseService::class)->delete($this->courseId, self::OWNER);
            } catch (\Throwable $e) {
                // already deleted by the test
            }
            $db = Server::get(IDBConnection::class);
            $qb = $db->getQueryBuilder();
            $qb->delete('learning_doc_opens')->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId)))->executeStatement();
            Server::get(NoticeEvidenceStore::class)->sweepOrphans(0);
        }
        foreach ($this->tmpFiles as $path) {
            @unlink($path);
        }
        $this->cleanUsers();
    }

    public function testANewVersionReplacesTheContentAndTheLearnerOpensTheNewOne(): void {
        $documents = Server::get(NoticeDocumentService::class);
        $evidence = Server::get(NoticeEvidenceStore::class);
        $v1 = "# Hausordnung\n\nRuhezeit ab 22 Uhr.\n";
        $v2 = "# Hausordnung\n\nRuhezeit ab 21 Uhr.\n";

        $created = $documents->upload($this->courseId, self::OWNER, $this->upload('hausordnung.md', $v1), 'Hausordnung');
        $docId = (int)$created['document_id'];
        $this->assertSame(1, $created['version']['version_no']);
        $this->assertSame(hash('sha256', $v1), $created['version']['content_sha256']);
        $this->assertTrue($evidence->has($this->courseId, hash('sha256', $v1), strlen($v1)), 'evidence copy of version 1');

        $file = $this->ownerFile($docId);
        $fileId = $file->getId();
        $this->assertSame($v1, $file->getContent());
        $this->assertSame(200, $this->download(self::LEARNER, $docId), 'the learner opens version 1');
        $openV1 = Server::get(DocOpenMapper::class)->lastOpens($this->courseId, self::LEARNER, [$docId], true)[$docId] ?? null;
        $this->assertNotNull($openV1);
        $this->assertSame([hash('sha256', $v1), 1], [$openV1['doc_version'], $openV1['notice_version_no']], 'the bytes and the number of the version served');
        $this->assertTrue(RequiredDocumentService::noticeOpenCounts($openV1, 1), 'before the new version the open counts');

        $published = $documents->publishVersion($this->courseId, $docId, self::OWNER, $this->upload('hausordnung.md', $v2), 'Ruhezeit früher');
        $this->assertSame(2, $published['version']['version_no']);
        $this->assertTrue($evidence->has($this->courseId, hash('sha256', $v2), strlen($v2)), 'evidence copy of version 2');
        $this->assertTrue($evidence->has($this->courseId, hash('sha256', $v1), strlen($v1)), 'version 1 stays as evidence');

        $file = $this->ownerFile($docId);
        $this->assertSame($fileId, $file->getId(), 'the same file, not a new one');
        $this->assertSame($v2, $file->getContent());
        // Neither the file version (mtime + size without a storage checksum, which a same-size
        // edit within one second keeps) nor the time: the version number retires the open.
        $this->assertFalse(RequiredDocumentService::noticeOpenCounts($openV1, 2), 'the open of version 1 no longer counts');

        $this->assertSame(200, $this->download(self::LEARNER, $docId), 'the learner opens version 2');
        $openV2 = Server::get(DocOpenMapper::class)->lastOpens($this->courseId, self::LEARNER, [$docId], true)[$docId] ?? null;
        $this->assertNotNull($openV2);
        $this->assertSame([hash('sha256', $v2), 2], [$openV2['doc_version'], $openV2['notice_version_no']]);
        $this->assertTrue(RequiredDocumentService::noticeOpenCounts($openV2, 2), 'the open of version 2 counts');

        try {
            $documents->publishVersion($this->courseId, $docId, self::OWNER, $this->upload('hausordnung.md', $v2), null);
            $this->fail('the same bytes again must be refused');
        } catch (NoticeException $e) {
            $this->assertSame(['identical', 409, ['version_no' => 2]], [$e->errorCode(), $e->status(), $e->details()]);
        }

        $history = $documents->listVersions($this->courseId, $docId, self::OWNER);
        $this->assertSame([2, 1], array_column($history, 'version_no'));
        $this->assertSame('Ruhezeit früher', $history[0]['change_note']);

        $view = Server::get(NoticeService::class)->managerView($this->courseId, self::OWNER);
        $this->assertSame([$docId], array_column($view['documents'], 'document_id'));
        $this->assertSame(2, $view['documents'][0]['version']['version_no']);
    }

    /**
     * Codex review: only the latest version's file version means "unchanged" now, so it must be
     * the token of the file as it is after the publish. A sync right after a new version finds
     * nothing; the content of version 1 written back in Files becomes version 3. The file is
     * resolved by its path: after the publish and a sync getById() found no node in the owner's
     * view (the file cache of the test user), the path always names the served file.
     */
    public function testASyncAfterAVersionFindsNothingAndARestoreBecomesAVersion(): void {
        $documents = Server::get(NoticeDocumentService::class);
        $sync = Server::get(NoticeSyncService::class);
        $a = "# Hausordnung\n\nRuhezeit ab 22 Uhr.\n";
        $b = "# Hausordnung\n\nRuhezeit ab 21 Uhr.\n";
        $docId = (int)$documents->upload($this->courseId, self::OWNER, $this->upload('hausordnung.md', $a), 'Hausordnung')['document_id'];
        Server::get(NoticeService::class)->publish($this->courseId, self::OWNER);
        sleep(1);
        $documents->publishVersion($this->courseId, $docId, self::OWNER, $this->upload('hausordnung.md', $b), null);

        $this->assertSame(0, $sync->syncNow($this->courseId, self::OWNER)['versions'], 'the published version is the file as it is');
        sleep(1);
        $this->ownerFile($docId)->putContent($a);
        $this->assertSame(1, $sync->syncNow($this->courseId, self::OWNER)['versions'], 'the restored content is a new version');
        $history = $documents->listVersions($this->courseId, $docId, self::OWNER);
        $this->assertSame([3, hash('sha256', $a)], [$history[0]['version_no'], $history[0]['content_sha256']]);
        $this->assertSame(0, $sync->syncNow($this->courseId, self::OWNER)['versions'], 'and is then the latest');
    }

    /**
     * The file edited in Files (same size, no sync yet), then an upload: the edit is registered and
     * named first, nothing is overwritten; the second upload replaces it.
     */
    public function testAnUploadOverAnEditInFilesRegistersTheEditFirst(): void {
        $documents = Server::get(NoticeDocumentService::class);
        $a = "# Hausordnung\n\nRuhezeit ab 22 Uhr.\n";
        $edit = "# Hausordnung\n\nRuhezeit ab 23 Uhr.\n";
        $new = "# Hausordnung\n\nRuhezeit ab 21 Uhr.\n";
        $docId = (int)$documents->upload($this->courseId, self::OWNER, $this->upload('hausordnung.md', $a), 'Hausordnung')['document_id'];
        Server::get(NoticeService::class)->publish($this->courseId, self::OWNER);
        $this->ownerFile($docId)->putContent($edit);

        try {
            $documents->publishVersion($this->courseId, $docId, self::OWNER, $this->upload('hausordnung.md', $new), null);
            $this->fail('the edit must be named first');
        } catch (NoticeException $e) {
            $this->assertSame(['files_edit_registered', 409, ['version_no' => 2]], [$e->errorCode(), $e->status(), $e->details()]);
        }
        $this->assertSame($edit, $this->ownerFile($docId)->getContent(), 'the edit is still the file');
        $this->assertTrue(Server::get(NoticeEvidenceStore::class)->has($this->courseId, hash('sha256', $edit), strlen($edit)), 'and kept as a version');

        $this->assertSame(3, $documents->publishVersion($this->courseId, $docId, self::OWNER, $this->upload('hausordnung.md', $new), null)['version']['version_no']);
        $this->assertSame($new, $this->ownerFile($docId)->getContent());
        $this->assertSame(['new_file', 'detected', 'initial'], array_column($documents->listVersions($this->courseId, $docId, self::OWNER), 'reason'));
    }

    public function testTheSweepRemovesUnnamedCopiesAndTheFolderOfADeletedNotice(): void {
        $content = "%PDF-1.4\n% test\n";
        Server::get(NoticeDocumentService::class)->upload($this->courseId, self::OWNER, $this->upload('regeln.pdf', $content));
        $evidence = Server::get(NoticeEvidenceStore::class);
        $this->assertTrue($evidence->has($this->courseId, hash('sha256', $content), strlen($content)));

        // a copy no version row names (a publish that failed after writing it) goes once it is old
        $orphan = "orphan bytes\n";
        $evidence->put($this->courseId, hash('sha256', $orphan), $this->stream($orphan), strlen($orphan));
        $evidence->sweepOrphans(3600);
        $this->assertTrue($evidence->has($this->courseId, hash('sha256', $orphan), strlen($orphan)), 'a fresh orphan may still be a publish in progress');
        $evidence->sweepOrphans(-60);
        $this->assertFalse($evidence->has($this->courseId, hash('sha256', $orphan), strlen($orphan)), 'an old orphan goes');
        $this->assertTrue($evidence->has($this->courseId, hash('sha256', $content), strlen($content)), 'a copy a version names stays');

        Server::get(CourseService::class)->delete($this->courseId, self::OWNER);
        $removed = $evidence->sweepOrphans();
        $this->assertGreaterThanOrEqual(1, $removed['folders']);
        $this->assertFalse($evidence->has($this->courseId, hash('sha256', $content), strlen($content)));
    }

    public function testTheDailyJobGetsTheEvidenceStore(): void {
        // optional constructor argument: a wiring gap would never sweep, silently
        $job = Server::get(ConsistencyCheckJob::class);
        $this->assertInstanceOf(NoticeEvidenceStore::class, (new \ReflectionProperty(ConsistencyCheckJob::class, 'noticeEvidence'))->getValue($job));
    }

    /** @return resource */
    private function stream(string $bytes) {
        $handle = fopen('php://memory', 'r+');
        $this->assertIsResource($handle);
        fwrite($handle, $bytes);
        rewind($handle);
        return $handle;
    }

    private function upload(string $name, string $content): NoticeUpload {
        $path = tempnam(sys_get_temp_dir(), 'iwp2');
        $this->assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;
        return new NoticeUpload($name, $path);
    }

    /** The document's file in the owner's notice folder, by its path (see the restore test). */
    private function ownerFile(int $docId): File {
        $course = Server::get(CourseMapper::class)->findById((int)$this->courseId);
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select('file_name')->from('learning_course_documents')->where($qb->expr()->eq('id', $qb->createNamedParameter($docId)));
        $result = $qb->executeQuery();
        $name = (string)$result->fetchOne();
        $result->closeCursor();
        $node = Server::get(IRootFolder::class)->getUserFolder(self::OWNER)->get(NoticeDocumentService::folderPath($course) . '/' . $name);
        $this->assertInstanceOf(File::class, $node);
        return $node;
    }

    /** The real download route as that user; returns the status. */
    private function download(string $uid, int $docId): int {
        $controller = new DocumentController('learning', Server::get(IRequest::class), Server::get(DocumentService::class),
            Server::get(CourseService::class), Server::get(RoleService::class), Server::get(LoggerInterface::class),
            $uid, Server::get(RequiredDocumentService::class), Server::get(NoticeVersionMapper::class), Server::get(NoticeEvidenceStore::class));
        $response = $controller->download($this->courseId, $docId);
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
