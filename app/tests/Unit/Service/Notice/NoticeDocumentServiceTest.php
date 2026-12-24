<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseDocument;
use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseVideo;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeDueService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeLock;
use OCA\Learning\Service\Notice\NoticeNotificationQueue;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCA\Learning\Service\RequiredDocumentService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The documents of a notice: the folder in the owner's home, the upload of a new document and
 * new versions of it. What must hold:
 *  - only PDF and Markdown, a PDF that starts like one, nothing above the size limit, a plain
 *    file name (no path, no dot segment), no second document of the same name;
 *  - the file goes into the owner's folder also when a co-instructor uploads it;
 *  - a failure of the rows undoes the file write (an upload's file is deleted, a version's old
 *    bytes are put back from the evidence copy) and reaches the caller;
 *  - a new version keeps the file (same id), counts up and moves confirm_after, so a confirmation
 *    from before stops counting even when the file version hash stays the same;
 *  - the same bytes again is 409 'identical', "everyone confirm again" (reconfirm) works;
 *  - another course's document is 404;
 *  - the checks that read the stored state, the file write and the rows run under the course's
 *    lock (two uploads of one name, two publishes of one document), a taken lock is 409 'busy',
 *    and a failed version puts back the bytes of the version that is the latest after the rollback;
 *  - a file edited in Files is never overwritten unseen: the upload is refused once, the edit is
 *    registered as a version, and a later failed upload puts back exactly that edit;
 *  - "identical" and "reconfirm" compare with the bytes the file holds now, not only with the
 *    latest row (an edit in Files is not registered before the sync job).
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeDocumentServiceTest extends TestCase {
    private const NOW = 1_765_000_000;
    private const COURSE = 42;

    /** @var list<string> */
    private array $tmpFiles = [];

    private CourseMapper&MockObject $courseMapper;
    private IRootFolder&MockObject $root;
    private CourseService&MockObject $courseService;
    private CourseDocumentMapper&MockObject $documentMapper;
    private CourseVideoMapper&MockObject $videoMapper;
    private NoticeVersionMapper&MockObject $versionMapper;
    private RequiredDocumentService&MockObject $required;
    private DocumentService&MockObject $documentService;
    private NoticeEvidenceStore&MockObject $evidence;
    private AuditService&MockObject $audit;
    private IDBConnection&MockObject $db;
    private IAppConfig&MockObject $appConfig;
    private NoticeDueService&MockObject $dues;
    private bool $inTransaction = false;
    /** @var list<array{int, int, int, bool}> new versions noted for the bells: course, document, version, in a transaction */
    private array $noted = [];
    /** whether the course's lock is held right now (fake ILockingProvider) */
    private bool $locked = false;
    /** @var list<string> acquire/release log of the lock */
    private array $lockLog = [];
    private bool $lockTaken = false;
    /** @var list<NoticeVersion> */
    private array $insertedVersions = [];

    protected function setUp(): void {
        $this->noted = [];
        $this->dues = $this->createMock(NoticeDueService::class);
        $this->courseMapper = $this->createMock(CourseMapper::class);
        $this->root = $this->createMock(IRootFolder::class);
        $this->courseService = $this->createMock(CourseService::class);
        $this->documentMapper = $this->createMock(CourseDocumentMapper::class);
        $this->videoMapper = $this->createMock(CourseVideoMapper::class);
        $this->versionMapper = $this->createMock(NoticeVersionMapper::class);
        $this->required = $this->createMock(RequiredDocumentService::class);
        $this->documentService = $this->createMock(DocumentService::class);
        $this->evidence = $this->createMock(NoticeEvidenceStore::class);
        $this->audit = $this->createMock(AuditService::class);
        $this->appConfig = $this->createMock(IAppConfig::class);
        $this->appConfig->method('getValueInt')->willReturnCallback(static fn (string $app, string $key, int $default) => $default);

        $this->db = $this->createMock(IDBConnection::class);
        $this->db->method('beginTransaction')->willReturnCallback(function (): void {
            $this->inTransaction = true;
        });
        $this->db->method('commit')->willReturnCallback(function (): void {
            $this->inTransaction = false;
        });
        $this->db->method('rollBack')->willReturnCallback(function (): void {
            $this->inTransaction = false;
        });
        $this->db->method('inTransaction')->willReturnCallback(fn (): bool => $this->inTransaction);

        $this->courseService->method('assertInstructorOfCourse')->willReturnCallback(function (int $courseId, string $uid): Course {
            if (!in_array($uid, ['owner', 'co'], true)) {
                throw new ForbiddenException('No permission');
            }
            return $this->course();
        });
        $this->documentMapper->method('insert')->willReturnCallback(static function (CourseDocument $doc): CourseDocument {
            $doc->setId(7);
            return $doc;
        });
        $this->required->method('changeRequired')->willReturnCallback(static function (int $courseId, array $add): array {
            foreach ($add as $row) {
                $row->setId(70);
            }
            return $add;
        });
        $this->versionMapper->method('insert')->willReturnCallback(function (NoticeVersion $v): NoticeVersion {
            $v->setId(100 + count($this->insertedVersions));
            $this->insertedVersions[] = $v;
            return $v;
        });
        $this->videoMapper->method('findByCourse')->willReturn([]);
    }

    protected function tearDown(): void {
        foreach ($this->tmpFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function service(): NoticeDocumentService {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturnCallback(function (string $uid): ?IUser {
            $user = $this->createMock(IUser::class);
            $user->method('getDisplayName')->willReturn('Name of ' . $uid);
            return $user;
        });
        $queue = $this->createMock(NoticeNotificationQueue::class);
        $queue->method('versionPublished')->willReturnCallback(function (int $courseId, int $documentId, int $versionNo): void {
            $this->noted[] = [$courseId, $documentId, $versionNo, $this->inTransaction];
        });
        return new NoticeDocumentService(
            $this->courseMapper, $this->root, $this->courseService, $this->documentMapper, $this->videoMapper,
            $this->versionMapper, $this->required, $this->documentService, $this->evidence, $this->lock(), $this->audit,
            $this->db, $time, $this->appConfig, $users, $this->createMock(LoggerInterface::class), $this->dues, $queue,
        );
    }

    /** The real NoticeLock over a fake provider; $lockTaken = somebody else holds it (no waiting). */
    private function lock(): NoticeLock {
        $provider = $this->createMock(ILockingProvider::class);
        $provider->method('acquireLock')->willReturnCallback(function (string $key, int $type): void {
            $this->assertSame('learning/notice/' . self::COURSE, $key);
            $this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
            if ($this->lockTaken) {
                throw new LockedException($key);
            }
            $this->assertFalse($this->locked, 'not taken twice');
            $this->locked = true;
            $this->lockLog[] = 'acquire';
        });
        $provider->method('releaseLock')->willReturnCallback(function (): void {
            $this->locked = false;
            $this->lockLog[] = 'release';
        });
        return new class($provider) extends NoticeLock {
            protected function waitMs(): int {
                return 0;
            }
        };
    }

    private function assertLocked(string $what): void {
        $this->assertTrue($this->locked, $what . ' runs under the course\'s lock');
    }

    /** @return resource */
    private static function memory(string $bytes) {
        $s = fopen('php://memory', 'w+b');
        fwrite($s, $bytes);
        rewind($s);
        return $s;
    }

    private function course(?string $folder = '/Learning notices/42', string $type = 'notice'): Course {
        $course = new Course();
        $course->setId(self::COURSE);
        $course->setInstructorId('owner');
        $course->setMaterialFolder($folder);
        $course->setCourseType($type);
        return $course;
    }

    private function upload(string $name, string $bytes): NoticeUpload {
        $path = (string)tempnam(sys_get_temp_dir(), 'ntc');
        file_put_contents($path, $bytes);
        $this->tmpFiles[] = $path;
        return new NoticeUpload($name, $path);
    }

    /** The owner's home with the existing course folder; $folder is that folder. */
    private function homeWith(Folder&MockObject $folder): void {
        $base = $this->createMock(Folder::class);
        $base->method('get')->willReturnCallback(static fn (string $name): Folder => $name === '42' ? $folder : throw new NotFoundException($name));
        $home = $this->createMock(Folder::class);
        $home->method('get')->willReturnCallback(static fn (string $name): Folder => $name === 'Learning notices' ? $base : throw new NotFoundException($name));
        $this->root->method('getUserFolder')->willReturnCallback(function (string $uid) use ($home): Folder {
            $this->assertSame('owner', $uid, 'the notice folder is always the owner\'s');
            return $home;
        });
    }

    private function file(int $id = 555, string $checksum = 'SHA1:aaa'): File&MockObject {
        $file = $this->createMock(File::class);
        $file->method('getId')->willReturn($id);
        $file->method('getChecksum')->willReturn($checksum);
        $file->method('getMTime')->willReturn(self::NOW);
        $file->method('getSize')->willReturn(10);
        return $file;
    }

    // ---- ensureFolder (WP1) ----

    public function testCreatesBothLevelsAndRecordsThePath(): void {
        $leaf = $this->createMock(Folder::class);
        $base = $this->createMock(Folder::class);
        $base->expects($this->once())->method('get')->with('42')->willThrowException(new NotFoundException());
        $base->expects($this->once())->method('newFolder')->with('42')->willReturn($leaf);
        $home = $this->createMock(Folder::class);
        $home->expects($this->once())->method('get')->with('Learning notices')->willThrowException(new NotFoundException());
        $home->expects($this->once())->method('newFolder')->with('Learning notices')->willReturn($base);
        $this->root->expects($this->once())->method('getUserFolder')->with('owner')->willReturn($home);
        $course = $this->course(null);
        $this->courseMapper->expects($this->once())->method('update')->with($course);

        $this->assertSame($leaf, $this->service()->ensureFolder($course));
        $this->assertSame('/Learning notices/42', $course->getMaterialFolder());
    }

    public function testReusesExistingFoldersWithoutWritingTheCourseAgain(): void {
        $leaf = $this->createMock(Folder::class);
        $leaf->expects($this->never())->method('newFolder');
        $this->homeWith($leaf);
        $this->courseMapper->expects($this->never())->method('update');

        $this->assertSame($leaf, $this->service()->ensureFolder($this->course()));
    }

    public function testAFileInTheWayIsAnError(): void {
        $home = $this->createMock(Folder::class);
        $home->method('get')->willReturn($this->createMock(File::class));
        $this->root->method('getUserFolder')->willReturn($home);
        $this->courseMapper->expects($this->never())->method('update');

        $this->expectException(\RuntimeException::class);
        $this->service()->ensureFolder($this->course(null));
    }

    // ---- upload ----

    private function assertRefused(string $code, callable $action, int $status = 400): void {
        try {
            $action();
            $this->fail('expected ' . $code);
        } catch (NoticeException $e) {
            $this->assertSame($code, $e->errorCode());
            $this->assertSame($status, $e->status());
        }
    }

    /** A folder that must not be written to. */
    private function untouchedFolder(): Folder&MockObject {
        $folder = $this->createMock(Folder::class);
        $folder->expects($this->never())->method('newFile');
        return $folder;
    }

    public function testUploadAcceptsOnlyPdfAndMarkdown(): void {
        $this->homeWith($this->untouchedFolder());
        $this->evidence->expects($this->never())->method('put');
        foreach (['Aushang.docx', 'Aushang.html', 'Aushang.markdown', 'Aushang'] as $name) {
            $this->assertRefused('invalid_type', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload($name, 'text')));
        }
    }

    public function testAPdfMustStartLikeOne(): void {
        $this->homeWith($this->untouchedFolder());
        $this->assertRefused('invalid_pdf', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', '<html>%PDF-1.7')));
        $this->assertRefused('empty_file', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', '')));
    }

    public function testTheSizeLimitIsTheAppValue(): void {
        $this->appConfig = $this->createMock(IAppConfig::class);
        $this->appConfig->method('getValueInt')->willReturn(1);
        $this->homeWith($this->untouchedFolder());
        try {
            $this->service()->upload(self::COURSE, 'owner', $this->upload('big.md', str_repeat('x', 1024 * 1024 + 1)));
            $this->fail('expected too_large');
        } catch (NoticeException $e) {
            $this->assertSame('too_large', $e->errorCode());
            $this->assertSame(413, $e->status());
            $this->assertSame(['max_mb' => 1], $e->details());
        }
    }

    /** @return array<string, array{string}> */
    public static function badNames(): array {
        return [
            'parent segment' => ['../a.pdf'],
            'sub folder' => ['sub/a.pdf'],
            'backslash' => ['sub\\a.pdf'],
            'hidden file' => ['.a.pdf'],
            'dot dot' => ['..'],
            'nul byte' => ["a\0.pdf"],
            'newline' => ["a\n.pdf"],
            'leading space' => [' a.pdf'],
            'empty' => [''],
            'too long' => [str_repeat('a', 252) . '.pdf'],
        ];
    }

    #[DataProvider('badNames')]
    public function testPathTricksAreRefused(string $name): void {
        $this->homeWith($this->untouchedFolder());
        $this->assertRefused('invalid_name', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload($name, "%PDF-1.7\n")));
    }

    public function testASecondDocumentOfTheSameNameIsRefused(): void {
        $folder = $this->untouchedFolder();
        $folder->expects($this->once())->method('nodeExists')->with('a.pdf')->willReturn(true);
        $this->homeWith($folder);
        $this->assertRefused('exists_use_new_version', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', "%PDF-1.7\n")), 409);
    }

    public function testARowOfTheSameNameIsRefusedEvenWhenTheFileIsGone(): void {
        $folder = $this->untouchedFolder();
        $folder->method('nodeExists')->willReturn(false);
        $this->homeWith($folder);
        $this->documentMapper->expects($this->once())->method('findByCourseAndPath')->with(self::COURSE, '/Learning notices/42/a.pdf')->willReturn(new CourseDocument());
        $this->assertRefused('exists_use_new_version', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', "%PDF-1.7\n")), 409);
    }

    public function testStrangersAreRefused(): void {
        $this->expectException(ForbiddenException::class);
        $this->service()->upload(self::COURSE, 'stranger', $this->upload('a.pdf', "%PDF-1.7\n"));
    }

    public function testANormalCourseIsNotANotice(): void {
        $this->courseService = $this->createMock(CourseService::class);
        $this->courseService->method('assertInstructorOfCourse')->willReturn($this->course('/Kurs', 'course'));
        $this->assertRefused('not_a_notice', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', "%PDF-1.7\n")), 404);
    }

    public function testACoInstructorUploadsIntoTheOwnersFolderAsVersionOne(): void {
        $bytes = "%PDF-1.7\nhello";
        // a new document of a published notice: rounds for everyone assigned now
        $this->dues->expects($this->once())->method('createForVersion')
            ->willReturnCallback(function (int $courseId, NoticeVersion $version): int {
                $this->assertTrue($this->inTransaction, 'rounds in the transaction of the upload');
                $this->assertSame([self::COURSE, 1], [$courseId, (int)$version->getVersionNo()]);
                return 0;
            });
        $file = $this->file();
        $folder = $this->createMock(Folder::class);
        $folder->method('nodeExists')->willReturn(false);
        $folder->expects($this->once())->method('newFile')
            ->with('Aushang.pdf', $this->callback(static fn ($stream): bool => is_resource($stream) && stream_get_contents($stream) === $bytes))
            ->willReturn($file);
        $this->homeWith($folder);
        $this->evidence->expects($this->once())->method('put')->with(self::COURSE, hash('sha256', $bytes), $this->anything(), strlen($bytes));
        $added = null;
        $this->required = $this->createMock(RequiredDocumentService::class);
        $this->required->expects($this->once())->method('changeRequired')->willReturnCallback(function (int $courseId, array $add, array $remove, string $actor) use (&$added): array {
            $this->assertSame([self::COURSE, [], 'co'], [$courseId, $remove, $actor]);
            $added = $add;
            $add[0]->setId(70);
            return $add;
        });
        $this->audit->expects($this->once())->method('logComplianceEvent')->with(
            ComplianceEventTypes::NOTICE_VERSION_PUBLISHED,
            'co',
            $this->callback(function (array $context) use ($bytes): bool {
                $this->assertSame([
                    'course_id' => self::COURSE,
                    'document_id' => 7,
                    'version_no' => 1,
                    'reason' => 'initial',
                    'content_sha256' => hash('sha256', $bytes),
                    'doc_version' => hash('sha256', 'checksum:SHA1:aaa'),
                    'content_id' => 70,
                ], $context, 'ids, hashes and numbers only: no file name, no title');
                return true;
            }),
        );
        $inserted = null;
        $this->documentMapper = $this->createMock(CourseDocumentMapper::class);
        $this->documentMapper->expects($this->once())->method('insert')->willReturnCallback(function (CourseDocument $doc) use (&$inserted): CourseDocument {
            $doc->setId(7);
            $inserted = $doc;
            return $doc;
        });

        $result = $this->service()->upload(self::COURSE, 'co', $this->upload('Aushang.pdf', $bytes), '  Hausordnung  ');

        $this->assertInstanceOf(CourseDocument::class, $inserted);
        $this->assertSame('/Learning notices/42/Aushang.pdf', $inserted->getFilePath(), 'the path a scan of the folder would store');
        $this->assertSame('pdf', $inserted->getFileType());
        $this->assertSame(555, $inserted->getFileId());
        $this->assertTrue(DocumentService::isInMaterialFolder($inserted, '/Learning notices/42'), 'the download route serves it');

        $this->assertIsArray($added);
        $this->assertCount(1, $added);
        /** @var CourseVideo $row */
        $row = $added[0];
        $this->assertSame('document', $row->getSourceType());
        $this->assertSame(7, $row->getDocumentId());
        $this->assertSame('7', $row->getVideoRef());
        $this->assertSame('Hausordnung', $row->getTitle());

        $this->assertCount(1, $this->insertedVersions);
        $v = $this->insertedVersions[0];
        $this->assertSame([1, 'initial', hash('sha256', $bytes), hash('sha256', $bytes), 'co', self::NOW], [
            $v->getVersionNo(), $v->getReason(), $v->getContentSha256(), $v->getBlobRef(), $v->getPublishedBy(), $v->getPublishedAt(),
        ]);
        $this->assertSame(7, $result['document_id']);
        $this->assertSame(70, $result['content_id']);
        $this->assertSame(1, $result['version']['version_no']);
        $this->assertSame('Name of co', $result['version']['published_by_name']);
        $this->assertArrayNotHasKey('published_by', $result['version'], 'no account names in the answer');
        $this->assertFalse($this->inTransaction);
        $this->assertSame([], $this->noted, 'no round (a draft, nobody assigned): no bell');
    }

    public function testANewDocumentOfAPublishedNoticeNotesItsBellsAfterTheCommit(): void {
        $this->dues->expects($this->once())->method('createForVersion')->willReturn(3);
        $folder = $this->createMock(Folder::class);
        $folder->method('nodeExists')->willReturn(false);
        $folder->method('newFile')->willReturn($this->file());
        $this->homeWith($folder);

        $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', "%PDF-1.7
hello"));

        $this->assertCount(1, $this->noted);
        $this->assertSame([self::COURSE, 1, false], [$this->noted[0][0], $this->noted[0][2], $this->noted[0][3]]);
    }

    public function testMarkdownIsStoredWithTheScansType(): void {
        $folder = $this->createMock(Folder::class);
        $folder->method('nodeExists')->willReturn(false);
        $folder->method('newFile')->willReturn($this->file());
        $this->homeWith($folder);
        $inserted = null;
        $this->documentMapper = $this->createMock(CourseDocumentMapper::class);
        $this->documentMapper->method('insert')->willReturnCallback(static function (CourseDocument $doc) use (&$inserted): CourseDocument {
            $doc->setId(8);
            $inserted = $doc;
            return $doc;
        });
        $this->service()->upload(self::COURSE, 'owner', $this->upload('Regeln.md', "# Regeln\n"));
        $this->assertInstanceOf(CourseDocument::class, $inserted);
        $this->assertSame('markdown', $inserted->getFileType());
    }

    public function testADatabaseFailureDeletesTheWrittenFile(): void {
        $file = $this->file();
        $file->method('fopen')->willReturnCallback(static fn () => self::memory("%PDF-1.7\n"));
        $file->expects($this->once())->method('delete');
        $folder = $this->createMock(Folder::class);
        $folder->method('nodeExists')->willReturn(false);
        $folder->method('newFile')->willReturn($file);
        $this->homeWith($folder);
        $this->versionMapper = $this->createMock(NoticeVersionMapper::class);
        $this->versionMapper->method('insert')->willThrowException(new \RuntimeException('db down'));
        $this->audit->expects($this->never())->method('logComplianceEvent');
        $this->db->expects($this->never())->method('commit');

        try {
            $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', "%PDF-1.7\n"));
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }
        $this->assertFalse($this->inTransaction, 'rolled back');
    }

    /**
     * A course folder that keeps one file named a.pdf: newFile() creates it, delete() removes it.
     *
     * @param string|null $content its bytes, null = there is none
     * @param bool $breaks newFile() stops half-way
     */
    private function folderKeeping(?string &$content, bool $breaks = false): Folder&MockObject {
        $file = $this->file(777);
        $file->method('fopen')->willReturnCallback(static function () use (&$content) {
            return self::memory((string)$content);
        });
        $file->method('delete')->willReturnCallback(static function () use (&$content): void {
            $content = null;
        });
        $folder = $this->createMock(Folder::class);
        $folder->method('nodeExists')->willReturnCallback(static function () use (&$content): bool {
            return $content !== null;
        });
        $folder->method('get')->willReturn($file);
        $folder->method('newFile')->willReturnCallback(static function (string $name, $stream) use (&$content, $breaks, $file): File {
            $bytes = (string)stream_get_contents($stream);
            $content = $breaks ? substr($bytes, 0, 5) : $bytes;
            if ($breaks) {
                throw new \RuntimeException('no space left');
            }
            return $file;
        });
        $this->homeWith($folder);
        return $folder;
    }

    private function assertFailsWith(string $message, callable $action): void {
        try {
            $action();
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /** Half a file must not stay: its name would be taken for good, though no document exists. */
    public function testANewFileThatStopsHalfwayIsRemoved(): void {
        $content = null;
        $this->folderKeeping($content, true);
        $this->assertFailsWith('no space left', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', "%PDF-1.7\nneu")));
        $this->assertNull($content);
    }

    /** Saved in Files between our write and the failing rows: the undo does not delete that save. */
    public function testTheUndoOfAnUploadLeavesASaveThatCameAfterTheWrite(): void {
        $content = null;
        $this->folderKeeping($content);
        $this->required = $this->createMock(RequiredDocumentService::class);
        $this->required->method('changeRequired')->willReturnCallback(static function () use (&$content): array {
            $content = 'saved meanwhile';
            throw new \RuntimeException('db down');
        });
        $this->assertFailsWith('db down', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', "%PDF-1.7\nneu")));
        $this->assertSame('saved meanwhile', $content);
    }

    /** A document deleted in Files comes back with a new version; half of it must not (the sync would publish that). */
    public function testARecreatedFileThatStopsHalfwayIsRemoved(): void {
        $content = null;
        $this->folderKeeping($content, true);
        $this->documentMapper->method('findById')->willReturn($this->doc());
        $this->versionMapper->method('findLatest')->willReturn($this->version(1, str_repeat('b', 64)));
        $this->documentService->method('resolveMaterialFile')->willThrowException(new NotFoundException('gone'));
        $this->assertFailsWith('no space left', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nneu"), null));
        $this->assertNull($content);
    }

    /** The undo needs the copy of the previous bytes: when it is missing, it is made before the file is replaced. */
    public function testAMissingCopyOfThePreviousBytesIsMadeBeforeTheyAreReplaced(): void {
        $a = "%PDF-1.7\npublished";
        $content = $a;
        $written = [];
        $file = $this->file();
        $this->holds($file, $content, $written);
        $this->existing($file, hash('sha256', $a));
        $kept = [];
        $this->evidence->method('has')->willReturnCallback(static function (int $c, string $sha) use (&$kept): bool {
            return isset($kept[$sha]);
        });
        $this->evidence->method('put')->willReturnCallback(static function (int $c, string $sha, $stream) use (&$kept): void {
            $kept[$sha] = (string)stream_get_contents($stream);
        });
        $this->evidence->method('read')->willReturnCallback(static function (int $c, string $sha) use (&$kept) {
            return self::memory($kept[$sha] ?? throw new NotFoundException($sha));
        });
        $this->documentMapper->method('setConfirmAfter')->willThrowException(new \RuntimeException('db down'));
        $this->assertFailsWith('db down', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nneu"), null));
        $this->assertSame($a, $content);
    }

    // ---- publishVersion ----

    private function doc(int $id = 7, int $courseId = self::COURSE, string $name = 'a.pdf'): CourseDocument {
        $doc = new CourseDocument();
        $doc->setId($id);
        $doc->setCourseId($courseId);
        $doc->setFileName($name);
        $doc->setFilePath('/Learning notices/42/' . $name);
        $doc->setFileType(str_ends_with($name, '.md') ? 'markdown' : 'pdf');
        $doc->setFileId(555);
        return $doc;
    }

    private function version(int $no, string $sha): NoticeVersion {
        $v = new NoticeVersion();
        $v->setId(90 + $no);
        $v->setCourseId(self::COURSE);
        $v->setDocumentId(7);
        $v->setVersionNo($no);
        $v->setReason($no === 1 ? 'initial' : 'new_file');
        $v->setContentSha256($sha);
        $v->setBlobRef($sha);
        $v->setPublishedAt(self::NOW - 1000);
        $v->setPublishedBy('owner');
        return $v;
    }

    /**
     * Makes $file hold $content like a real file: fopen() reads it, putContent() replaces it.
     *
     * @param list<string> $written what was written, in order
     */
    private function holds(File&MockObject $file, string &$content, array &$written = []): void {
        $file->method('fopen')->willReturnCallback(static function () use (&$content) {
            return self::memory($content);
        });
        $file->method('putContent')->willReturnCallback(static function ($stream) use (&$content, &$written): void {
            $content = (string)stream_get_contents($stream);
            $written[] = $content;
        });
    }

    /** The existing document 7 with its file and a latest version of $latestSha. */
    private function existing(File&MockObject $file, string $latestSha, int $latestNo = 1): CourseDocument {
        $doc = $this->doc();
        $this->documentMapper->method('findById')->willReturnCallback(static fn (int $id): CourseDocument => $id === 7 ? $doc : throw new DoesNotExistException('no ' . $id));
        $latest = $this->version($latestNo, $latestSha);
        $this->versionMapper->method('findLatest')->willReturnCallback(static fn (int $c, int $d): ?NoticeVersion => [$c, $d] === [self::COURSE, 7] ? $latest : null);
        $folder = $this->createMock(Folder::class);
        $file->method('getParent')->willReturn($folder);
        $this->documentService->method('resolveMaterialFile')->willReturn([$doc, $file]);
        return $doc;
    }

    public function testANewVersionKeepsTheFileCountsUpAndMovesConfirmAfter(): void {
        $file = $this->file();
        $new = "%PDF-1.7\nversion two";
        $file->expects($this->once())->method('putContent')->with($this->callback(static fn ($s): bool => is_resource($s) && stream_get_contents($s) === $new));
        $file->method('fopen')->willReturnCallback(static fn () => self::memory("%PDF-1.7\nversion one"));
        $doc = $this->existing($file, hash('sha256', "%PDF-1.7\nversion one"), 3);
        $this->documentMapper->expects($this->once())->method('setConfirmAfter')->with(self::COURSE, 7, self::NOW)->willReturn(1);
        $this->documentMapper->expects($this->once())->method('update')->with($doc);
        $this->audit->expects($this->once())->method('logComplianceEvent')->with(ComplianceEventTypes::NOTICE_VERSION_PUBLISHED, 'owner', $this->anything());
        // everyone assigned now gets a round of the new version, in the same transaction
        $this->dues->expects($this->once())->method('createForVersion')
            ->willReturnCallback(function (int $courseId, NoticeVersion $version, int $now): int {
                $this->assertTrue($this->inTransaction, 'rounds in the transaction of the version');
                $this->assertSame([self::COURSE, 4, self::NOW], [$courseId, (int)$version->getVersionNo(), $now]);
                return 2;
            });

        $result = $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('anything.pdf', $new), ' Abschnitt 3 neu ');

        $v = $this->insertedVersions[0];
        $this->assertSame([4, 'new_file', 'Abschnitt 3 neu', hash('sha256', $new), 'a.pdf'], [
            $v->getVersionNo(), $v->getReason(), $v->getChangeNote(), $v->getContentSha256(), $v->getFileName(),
        ]);
        $this->assertSame(555, $doc->getFileId(), 'same file, same id');
        $this->assertSame('a.pdf', $doc->getFileName(), 'the name stays');
        $this->assertSame(self::NOW, $doc->getConfirmAfter());
        $this->assertSame(4, $result['version']['version_no']);
        $this->assertSame([[self::COURSE, 7, 4, false]], $this->noted, 'the bells are noted after the commit');
    }

    public function testTheSameBytesAreIdenticalAndWriteNothing(): void {
        $bytes = "%PDF-1.7\nsame";
        $file = $this->file();
        $file->method('fopen')->willReturnCallback(static fn () => self::memory($bytes));
        $file->expects($this->never())->method('putContent');
        $this->existing($file, hash('sha256', $bytes), 2);
        $this->documentMapper->expects($this->never())->method('setConfirmAfter');
        try {
            $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $bytes), null);
            $this->fail('expected identical');
        } catch (NoticeException $e) {
            $this->assertSame(['identical', 409, ['version_no' => 2]], [$e->errorCode(), $e->status(), $e->details()]);
        }
        $this->assertSame([], $this->insertedVersions);
    }

    public function testReconfirmRegistersTheCurrentBytesAgainWithoutWriting(): void {
        $bytes = "%PDF-1.7\nsame";
        $file = $this->file();
        $file->expects($this->never())->method('putContent');
        $file->method('fopen')->willReturnCallback(static function () use ($bytes) {
            $s = fopen('php://memory', 'w+b');
            fwrite($s, $bytes);
            rewind($s);
            return $s;
        });
        $this->existing($file, hash('sha256', $bytes), 2);
        $this->evidence->method('has')->willReturn(true);
        $this->evidence->expects($this->never())->method('put');
        $this->documentMapper->expects($this->once())->method('setConfirmAfter')->with(self::COURSE, 7, self::NOW)->willReturn(1);
        $this->documentMapper->expects($this->never())->method('update');

        $this->service()->publishVersion(self::COURSE, 7, 'owner', null, 'Bitte erneut lesen', 'reconfirm');

        $v = $this->insertedVersions[0];
        $this->assertSame([3, 'reconfirm', hash('sha256', $bytes), 'Bitte erneut lesen'], [$v->getVersionNo(), $v->getReason(), $v->getContentSha256(), $v->getChangeNote()]);
    }

    public function testAnUnknownReasonIsRefused(): void {
        $this->assertRefused('invalid_reason', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', null, null, 'detected'));
    }

    public function testAnotherTypeThanTheDocumentsIsRefused(): void {
        $file = $this->file();
        $file->expects($this->never())->method('putContent');
        $this->existing($file, str_repeat('a', 64));
        $this->assertRefused('type_mismatch', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.md', '# x'), null));
    }

    public function testADocumentOfAnotherCourseIsNotFound(): void {
        $this->documentMapper->method('findById')->willReturnCallback(fn (int $id): CourseDocument => $id === 7
            ? $this->doc(7, 99)
            : throw new DoesNotExistException('gone'));
        $this->documentMapper->expects($this->never())->method('setConfirmAfter');
        $this->assertRefused('not_found', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\n"), null), 404);
        $this->assertRefused('not_found', fn () => $this->service()->publishVersion(self::COURSE, 8, 'owner', $this->upload('a.pdf', "%PDF-1.7\n"), null), 404);
        $this->assertRefused('not_found', fn () => $this->service()->listVersions(self::COURSE, 7, 'owner'), 404);
    }

    public function testADatabaseFailurePutsThePreviousBytesBack(): void {
        $old = "%PDF-1.7\nversion one";
        $new = "%PDF-1.7\nversion two";
        $file = $this->file();
        $written = [];
        $content = $old;
        $this->holds($file, $content, $written);
        $this->existing($file, hash('sha256', $old));
        $this->evidence->expects($this->once())->method('read')->with(self::COURSE, hash('sha256', $old))->willReturnCallback(static function () use ($old) {
            $s = fopen('php://memory', 'w+b');
            fwrite($s, $old);
            rewind($s);
            return $s;
        });
        $this->documentMapper->method('setConfirmAfter')->willReturn(1);
        $this->versionMapper = $this->createMock(NoticeVersionMapper::class);
        $this->versionMapper->method('findLatest')->willReturn($this->version(1, hash('sha256', $old)));
        $this->versionMapper->method('insert')->willThrowException(new \RuntimeException('db down'));

        try {
            $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $new), null);
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }
        $this->assertSame([$new, $old], $written, 'the new bytes, then the previous ones back');
        $this->assertFalse($this->inTransaction);
        $this->assertSame([], $this->noted, 'a rolled back version rings no bell');
    }

    public function testAFileDeletedInFilesComesBackWithANewVersion(): void {
        $doc = $this->doc();
        $this->documentMapper->method('findById')->willReturn($doc);
        $this->documentMapper->method('setConfirmAfter')->willReturn(1);
        $this->versionMapper->method('findLatest')->willReturn($this->version(1, str_repeat('b', 64)));
        $this->documentService->method('resolveMaterialFile')->willThrowException(new NotFoundException('gone'));
        $recreated = $this->file(777);
        $folder = $this->createMock(Folder::class);
        $folder->expects($this->once())->method('nodeExists')->with('a.pdf')->willReturn(false);
        $folder->expects($this->once())->method('newFile')->with('a.pdf', $this->anything())->willReturn($recreated);
        $this->homeWith($folder);

        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nback"), null);

        $this->assertSame(777, $doc->getFileId(), 'the row follows the new file');
        $this->assertSame(2, $this->insertedVersions[0]->getVersionNo());
    }

    /**
     * The point of confirm_after: after a new version an earlier confirmation stops counting,
     * also when the file version hash does not change (a storage without checksum and a new file
     * of the same size within the same second), and also when v3 has the bytes of v1.
     */
    public function testAnOldConfirmationStopsCountingEvenWithAnUnchangedChecksum(): void {
        $v1 = "%PDF-1.7\nversion one";
        $v2 = "%PDF-1.7\nversion two";
        $file = $this->file(555, 'SHA1:same-before-and-after');
        $file->method('fopen')->willReturnCallback(static fn () => self::memory($v1));
        $this->existing($file, hash('sha256', $v1));
        $confirmAfter = null;
        $this->documentMapper->method('setConfirmAfter')->willReturnCallback(static function (int $c, int $d, int $at) use (&$confirmAfter): int {
            $confirmAfter = $at;
            return 1;
        });
        $fileNow = ['version' => DocumentService::fileVersion($file), 'mtime' => self::NOW];
        $confirmation = ['confirmed_at' => self::NOW - 60, 'doc_version' => $fileNow['version']];
        $this->assertTrue(RequiredDocumentService::evaluate($confirmation, 0, $fileNow, false)['confirmed'], 'valid before the new version');

        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $v2), null);

        $this->assertSame($fileNow['version'], DocumentService::fileVersion($file), 'the hash did not change');
        $this->assertSame(self::NOW, $confirmAfter);
        $state = RequiredDocumentService::evaluate($confirmation, RequiredDocumentService::validFrom($confirmAfter, null), $fileNow, false);
        $this->assertFalse($state['confirmed']);
        $this->assertTrue($state['again']);
    }

    public function testRevertingToTheFirstContentIsANewVersionToo(): void {
        $v1 = "%PDF-1.7\nversion one";
        $file = $this->file();
        $file->expects($this->once())->method('putContent');
        $file->method('fopen')->willReturnCallback(static fn () => self::memory("%PDF-1.7\nversion two"));
        $this->existing($file, hash('sha256', "%PDF-1.7\nversion two"), 2);
        $this->documentMapper->expects($this->once())->method('setConfirmAfter')->with(self::COURSE, 7, self::NOW)->willReturn(1);

        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $v1), 'zurück zu Fassung 1');

        $v = $this->insertedVersions[0];
        $this->assertSame([3, hash('sha256', $v1)], [$v->getVersionNo(), $v->getContentSha256()]);
        // a confirmation of v1 from before v2 does not come back to life
        $fileNow = ['version' => DocumentService::fileVersion($file), 'mtime' => self::NOW];
        $old = ['confirmed_at' => self::NOW - 5000, 'doc_version' => $fileNow['version']];
        $this->assertFalse(RequiredDocumentService::evaluate($old, RequiredDocumentService::validFrom(self::NOW, null), $fileNow, false)['confirmed']);
    }

    public function testVersionsAreListedNewestFirstWithoutAccountNames(): void {
        $this->documentMapper->method('findById')->willReturn($this->doc());
        $detected = $this->version(2, str_repeat('c', 64));
        $detected->setReason('detected');
        $detected->setPublishedBy(null);
        $this->versionMapper->expects($this->once())->method('findByDocument')->with(self::COURSE, 7)->willReturn([$detected, $this->version(1, str_repeat('d', 64))]);

        $list = $this->service()->listVersions(self::COURSE, 7, 'co');

        $this->assertSame([2, 1], array_column($list, 'version_no'));
        $this->assertNull($list[0]['published_by_name'], 'changed in Files: nobody published it');
        $this->assertSame('Name of owner', $list[1]['published_by_name']);
        $this->assertArrayNotHasKey('published_by', $list[1]);
    }
    // ---- the course's lock, and the file as it is now (review of WP2) ----

    public function testAnUploadChecksTheNameAndWritesUnderTheCourseLock(): void {
        $folder = $this->createMock(Folder::class);
        $folder->method('nodeExists')->willReturnCallback(function (): bool {
            $this->assertLocked('the name check');
            return false;
        });
        $this->documentMapper->method('findByCourseAndPath')->willReturnCallback(function (): ?CourseDocument {
            $this->assertLocked('the row check');
            return null;
        });
        $this->evidence->method('put')->willReturnCallback(function (): void {
            $this->assertLocked('the evidence copy');
        });
        $folder->method('newFile')->willReturnCallback(function (): File {
            $this->assertLocked('the new file');
            return $this->file();
        });
        $this->audit->method('logComplianceEvent')->willReturnCallback(function (): void {
            $this->assertLocked('the rows');
            $this->assertTrue($this->inTransaction);
        });
        $this->homeWith($folder);

        $this->service()->upload(self::COURSE, 'owner', $this->upload('Hausordnung.pdf', "%PDF-1.7\nx"));

        $this->assertSame(['acquire', 'release'], $this->lockLog);
        $this->assertFalse($this->locked);
    }

    public function testATakenLockIsBusyAndTouchesNothing(): void {
        $this->lockTaken = true;
        $folder = $this->createMock(Folder::class);
        $folder->expects($this->never())->method('nodeExists');
        $folder->expects($this->never())->method('newFile');
        $this->homeWith($folder);
        $this->evidence->expects($this->never())->method('put');
        $this->assertRefused('busy', fn () => $this->service()->upload(self::COURSE, 'owner', $this->upload('a.pdf', "%PDF-1.7\nx")), 409);

        $file = $this->file();
        $file->expects($this->never())->method('putContent');
        $this->existing($file, str_repeat('a', 64));
        $this->versionMapper->expects($this->never())->method('findLatest');
        $this->assertRefused('busy', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nnew"), null), 409);
        $this->assertSame([], $this->insertedVersions);
    }

    /**
     * Two publishes of one document: the second waits for the first, so it reads the first one's
     * version as the latest. Under the lock happen: the read of the latest version, the file
     * write and the rows; the lock is released after the commit.
     */
    public function testANewVersionReadsTheLatestAndWritesUnderTheLock(): void {
        $file = $this->file();
        $file->method('putContent')->willReturnCallback(function (): void {
            $this->assertLocked('the file write');
        });
        $doc = $this->doc();
        $this->documentMapper->method('findById')->willReturn($doc);
        $this->versionMapper->method('findLatest')->willReturnCallback(function (): NoticeVersion {
            $this->assertLocked('the read of the latest version');
            return $this->version(1, hash('sha256', "%PDF-1.7\neins"));
        });
        $file->method('fopen')->willReturnCallback(static fn () => self::memory("%PDF-1.7\neins"));
        $file->method('getParent')->willReturn($this->createMock(Folder::class));
        $this->documentService->method('resolveMaterialFile')->willReturn([$doc, $file]);
        $this->documentMapper->method('setConfirmAfter')->willReturnCallback(function (): int {
            $this->assertLocked('the rows');
            return 1;
        });

        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nzwei"), null);

        $this->assertSame(['acquire', 'release'], $this->lockLog);
        $this->assertSame(2, $this->insertedVersions[0]->getVersionNo());
    }

    /**
     * Without file locking on the server the lock serialises nothing. Should another publish have
     * committed v2 (bytes W) while ours wrote its bytes and then lost the number, the undo must
     * leave W in the file (what v2 says), never the v1 bytes it read before.
     */
    public function testAFailedVersionRestoresTheBytesOfTheVersionThatIsLatestNow(): void {
        $v1 = "%PDF-1.7\nversion one";
        $winner = "%PDF-1.7\nversion of the other publish";
        $ours = "%PDF-1.7\nversion that lost";
        $file = $this->file();
        $written = [];
        $content = $v1;
        $this->holds($file, $content, $written);
        $doc = $this->doc();
        $this->documentMapper->method('findById')->willReturn($doc);
        $file->method('getParent')->willReturn($this->createMock(Folder::class));
        $this->documentService->method('resolveMaterialFile')->willReturn([$doc, $file]);
        $this->documentMapper->method('setConfirmAfter')->willReturn(1);
        $this->versionMapper = $this->createMock(NoticeVersionMapper::class);
        $latest = [$this->version(1, hash('sha256', $v1)), $this->version(2, hash('sha256', $winner))];
        $this->versionMapper->method('findLatest')->willReturnCallback(static function () use (&$latest): NoticeVersion {
            return count($latest) > 1 ? array_shift($latest) : $latest[0];
        });
        $this->versionMapper->method('insert')->willThrowException(new \OCP\DB\Exception(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, 'learn_ntcv_doc_no_uq'));
        $this->evidence->expects($this->once())->method('read')->willReturnCallback(static function (int $courseId, string $sha) use ($v1, $winner) {
            return self::memory($sha === hash('sha256', $winner) ? $winner : $v1);
        });

        $this->assertRefused('version_conflict', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $ours), null), 409);

        $this->assertSame([$ours, $winner], $written, 'the file ends with the bytes of the latest committed version');
        $this->assertFalse($this->locked);
    }

    /**
     * Document 7 with $published as version 2 and $content in the file; the versions are stored,
     * so findLatest() names what was inserted last. $failOn = the version number whose insert fails.
     *
     * @param list<string> $written
     */
    private function editedInFiles(string $published, string &$content, array &$written, ?int $failOn = null, string $docVersion = 'as published'): File&MockObject {
        $file = $this->file();
        $this->holds($file, $content, $written);
        $doc = $this->doc();
        $this->documentMapper->method('findById')->willReturn($doc);
        $this->documentMapper->method('setConfirmAfter')->willReturn(1);
        $file->method('getParent')->willReturn($this->createMock(Folder::class));
        $this->documentService->method('resolveMaterialFile')->willReturn([$doc, $file]);
        $first = $this->version(2, hash('sha256', $published));
        $first->setDocVersion($docVersion);
        $this->versionMapper = $this->createMock(NoticeVersionMapper::class);
        $this->versionMapper->method('findLatest')->willReturnCallback(fn (): NoticeVersion => $this->insertedVersions === [] ? $first : $this->insertedVersions[array_key_last($this->insertedVersions)]);
        $this->versionMapper->method('insert')->willReturnCallback(function (NoticeVersion $v) use ($failOn): NoticeVersion {
            if ((int)$v->getVersionNo() === $failOn) {
                throw new \RuntimeException('db down');
            }
            $v->setId(200 + count($this->insertedVersions));
            $this->insertedVersions[] = $v;
            return $v;
        });
        $kept = [];
        $this->evidence->method('put')->willReturnCallback(static function (int $courseId, string $sha, $stream) use (&$kept): void {
            $kept[$sha] = (string)stream_get_contents($stream);
        });
        $this->evidence->method('has')->willReturnCallback(static function (int $courseId, string $sha) use (&$kept): bool {
            return isset($kept[$sha]);
        });
        $kept[hash('sha256', $published)] = $published;
        $this->evidence->method('read')->willReturnCallback(static function (int $courseId, string $sha) use (&$kept) {
            return self::memory($kept[$sha] ?? throw new NotFoundException($sha));
        });
        return $file;
    }

    /**
     * Version 2 (bytes A) is published, then the file is edited in Files to X, which no sync has
     * seen yet. An upload must not replace X unseen: X becomes version 3 and the instructor is
     * told; uploading again replaces it.
     */
    public function testAnUploadEqualToTheEditInFilesIsPublishedAtOnce(): void {
        $x = "%PDF-1.7\nedited in Files";
        $content = $x;
        $written = [];
        $this->editedInFiles("%PDF-1.7\npublished", $content, $written);

        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $x), 'Ruhe ab 23 Uhr');

        $this->assertSame([], $written, 'the file holds these bytes already');
        $this->assertSame([[3, 'new_file', 'owner', 'Ruhe ab 23 Uhr', hash('sha256', $x)]], array_map(
            static fn (NoticeVersion $v): array => [$v->getVersionNo(), $v->getReason(), $v->getPublishedBy(), $v->getChangeNote(), $v->getContentSha256()], $this->insertedVersions));
    }

    /** @return array<string, array{\Throwable|null}> */
    public static function unreadable(): array {
        return ['no stream' => [null], 'the storage throws' => [new \RuntimeException('no key')]];
    }

    /** A blob that is gone or cannot be decrypted: only a new version repairs the document. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadable')]
    public function testAFileThatCannotBeReadIsReplaced(?\Throwable $error): void {
        $new = "%PDF-1.7\nuploaded";
        $written = [];
        $file = $this->file();
        $file->method('fopen')->willReturnCallback(static function () use ($error): bool {
            if ($error !== null) {
                throw $error;
            }
            return false;
        });
        $file->method('putContent')->willReturnCallback(static function ($stream) use (&$written): void {
            $written[] = (string)stream_get_contents($stream);
        });
        $this->existing($file, hash('sha256', "%PDF-1.7\npublished"));
        $this->documentMapper->method('setConfirmAfter')->willReturn(1);

        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $new), null);

        $this->assertSame([$new], $written);
        $this->assertCount(1, $this->insertedVersions);
    }

    public function testAFileLockedWhileReadingStopsTheUpload(): void {
        $file = $this->file();
        $file->method('fopen')->willThrowException(new LockedException('a.pdf'));
        $file->expects($this->never())->method('putContent');
        $this->existing($file, hash('sha256', "%PDF-1.7\npublished"));
        $this->expectException(LockedException::class);
        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nuploaded"), null);
    }

    public function testAnUploadOverAnEditInFilesKeepsTheEditAndSaysSoFirst(): void {
        $x = "%PDF-1.7\nedited in Files";
        $new = "%PDF-1.7\nuploaded";
        $content = $x;
        $written = [];
        $this->editedInFiles("%PDF-1.7\npublished", $content, $written);

        try {
            $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $new), null);
            $this->fail('expected files_edit_registered');
        } catch (NoticeException $e) {
            $this->assertSame(['files_edit_registered', 409, ['version_no' => 3]], [$e->errorCode(), $e->status(), $e->details()]);
        }
        $this->assertSame([], $written, 'the edited file is untouched');
        $this->assertSame([[3, 'detected', null, hash('sha256', $x)]], array_map(
            static fn (NoticeVersion $v): array => [$v->getVersionNo(), $v->getReason(), $v->getPublishedBy(), $v->getContentSha256()], $this->insertedVersions));

        $result = $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $new), null);
        $this->assertSame(4, $result['version']['version_no']);
        $this->assertSame($new, $content);
    }

    /** The bytes decide, not the file version: an edit of the same size within the same second is one too. */
    public function testAnEditUnderAnUnchangedFileVersionIsKeptToo(): void {
        $content = "%PDF-1.7\nedited in Files";
        $written = [];
        $this->editedInFiles("%PDF-1.7\npublished", $content, $written, null, DocumentService::fileVersion($this->file()));
        $this->assertRefused('files_edit_registered', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nuploaded"), null), 409);
        $this->assertSame([], $written);
        $this->assertCount(1, $this->insertedVersions);
    }

    /** The published bytes over an edit are no exception (and not "identical"). */
    public function testUploadingThePublishedBytesOverAnEditInFilesPutsThemBackOnTheSecondTry(): void {
        $a = "%PDF-1.7\npublished";
        $content = "%PDF-1.7\nedited in Files";
        $written = [];
        $this->editedInFiles($a, $content, $written);
        $this->assertRefused('files_edit_registered', fn () => $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $a), null), 409);

        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', $a), 'zurückgesetzt');
        $this->assertSame([$a], $written);
        $v = $this->insertedVersions[1];
        $this->assertSame([4, 'new_file', hash('sha256', $a)], [$v->getVersionNo(), $v->getReason(), $v->getContentSha256()]);
    }

    /** The undo restores what the file held before this upload: the edit, not the older published bytes. */
    public function testAFailedUploadAfterAnEditInFilesPutsTheEditBack(): void {
        $x = "%PDF-1.7\nedited in Files";
        $content = $x;
        $written = [];
        $this->editedInFiles("%PDF-1.7\npublished", $content, $written, 4);
        foreach (['files_edit_registered', 'db down'] as $expected) {
            try {
                $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nuploaded"), null);
                $this->fail('expected ' . $expected);
            } catch (NoticeException $e) {
                $this->assertSame($expected, $e->errorCode());
            } catch (\RuntimeException $e) {
                $this->assertSame($expected, $e->getMessage());
            }
            $this->assertSame($x, $content);
        }
    }

    /** Registering the edit fails: the caller gets the error and the edited file stays. */
    public function testAnEditThatCannotBeRegisteredStopsTheUpload(): void {
        $x = "%PDF-1.7\nedited in Files";
        $content = $x;
        $written = [];
        $this->editedInFiles("%PDF-1.7\npublished", $content, $written, 3);
        try {
            $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nuploaded"), null);
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }
        $this->assertSame([$x, []], [$content, $written]);
        $this->assertFalse($this->inTransaction);
    }

    /** A write that stops half-way (quota, storage) leaves half a file: the previous bytes come back. */
    public function testAWriteThatStopsHalfwayIsUndone(): void {
        $a = "%PDF-1.7\npublished";
        $content = $a;
        $file = $this->file();
        $file->method('fopen')->willReturnCallback(static function () use (&$content) {
            return self::memory($content);
        });
        $writes = 0;
        $file->method('putContent')->willReturnCallback(static function ($stream) use (&$content, &$writes): void {
            $bytes = (string)stream_get_contents($stream);
            if (++$writes === 1) {
                $content = substr($bytes, 0, 5);
                throw new \RuntimeException('no space left');
            }
            $content = $bytes;
        });
        $this->existing($file, hash('sha256', $a));
        $this->evidence->method('read')->willReturnCallback(static fn () => self::memory($a));
        try {
            $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nuploaded"), null);
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('no space left', $e->getMessage());
        }
        $this->assertSame($a, $content);
        $this->assertSame([], $this->insertedVersions);
    }

    /** Somebody is saving the file right now: nothing was written, so there is nothing to put back over their save. */
    public function testALockedFileIsNotTouchedAgain(): void {
        $a = "%PDF-1.7\npublished";
        $file = $this->file();
        $file->method('fopen')->willReturnCallback(static fn () => self::memory($a));
        $file->expects($this->once())->method('putContent')->willThrowException(new LockedException('a.pdf'));
        $this->existing($file, hash('sha256', $a));
        $this->evidence->expects($this->never())->method('read');
        $this->expectException(LockedException::class);
        $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nuploaded"), null);
    }

    /** Saved in Files between our write and the failing rows: that save stays, the next sync registers it. */
    public function testTheUndoLeavesASaveThatCameAfterTheWrite(): void {
        $a = "%PDF-1.7\npublished";
        $saved = "%PDF-1.7\nsaved meanwhile";
        $content = $a;
        $written = [];
        $file = $this->file();
        $this->holds($file, $content, $written);
        $this->existing($file, hash('sha256', $a));
        $this->evidence->method('read')->willReturnCallback(static fn () => self::memory($a));
        $this->documentMapper->method('setConfirmAfter')->willReturnCallback(static function () use (&$content, $saved): int {
            $content = $saved;
            throw new \RuntimeException('db down');
        });
        try {
            $this->service()->publishVersion(self::COURSE, 7, 'owner', $this->upload('a.pdf', "%PDF-1.7\nuploaded"), null);
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }
        $this->assertSame($saved, $content);
    }

    /** Reconfirm registers the latest version again; after an edit in Files it would register bytes nobody published. */
    public function testReconfirmIsRefusedWhileTheFileHoldsOtherBytes(): void {
        $file = $this->file();
        $file->method('fopen')->willReturnCallback(static fn () => self::memory("%PDF-1.7\nedited in Files"));
        $file->expects($this->never())->method('putContent');
        $this->existing($file, hash('sha256', "%PDF-1.7\npublished"), 2);
        $this->documentMapper->expects($this->never())->method('setConfirmAfter');
        $this->evidence->expects($this->never())->method('put');

        try {
            $this->service()->publishVersion(self::COURSE, 7, 'owner', null, null, 'reconfirm');
            $this->fail('expected file_changed');
        } catch (NoticeException $e) {
            $this->assertSame(['file_changed', 409, ['version_no' => 2]], [$e->errorCode(), $e->status(), $e->details()]);
        }
        $this->assertSame([], $this->insertedVersions);
    }

    // ---- the upload limit the form checks against ----

    /** @return array<string, array{string, int}> */
    public static function iniSizes(): array {
        return [
            'megabytes' => ['8M', 8 * 1024 * 1024],
            'gigabytes lower case' => ['1g', 1024 * 1024 * 1024],
            'kilobytes' => ['512K', 512 * 1024],
            'bytes' => ['1048576', 1048576],
            'none' => ['0', 0],
            'empty' => ['', 0],
            'nonsense' => ['viel', 0],
        ];
    }

    #[DataProvider('iniSizes')]
    public function testPhpIniSizesAreRead(string $value, int $bytes): void {
        $this->assertSame($bytes, NoticeDocumentService::iniBytes($value));
    }

    public function testTheEffectiveLimitIsTheLowerOfTheNoticesAndPhps(): void {
        $this->assertSame(50, NoticeDocumentService::effectiveLimitMb(50, 0), 'no PHP limit');
        $this->assertSame(8, NoticeDocumentService::effectiveLimitMb(50, 8 * 1024 * 1024));
        $this->assertSame(50, NoticeDocumentService::effectiveLimitMb(50, 512 * 1024 * 1024));
        $this->assertSame(1, NoticeDocumentService::effectiveLimitMb(50, 512 * 1024), 'never 0 MB');
    }

    // ---- changes made in Files (WP4, the sync job) ----

    /** Document 7 whose file now holds $bytes; its registered versions carry $knownDocVersions. */
    private function changedInFiles(string $bytes, string $latestSha, array $knownDocVersions, ?string $latestDocVersion = null): File&MockObject {
        $file = $this->file(555, 'SHA1:changed');
        $file->method('fopen')->willReturnCallback(static fn () => self::memory($bytes));
        $this->existing($file, $latestSha, 2);
        $latest = $this->version(2, $latestSha);
        $latest->setDocVersion($latestDocVersion);
        $this->dues->method('currentVersions')->willReturn([7 => $latest]);
        $this->versionMapper->method('findByDocument')->willReturn(array_map(function (string $dv): NoticeVersion {
            $v = $this->version(1, 'x');
            $v->setDocVersion($dv);
            return $v;
        }, $knownDocVersions));
        return $file;
    }

    public function testAChangeInFilesBecomesAVersionThatMovesConfirmAfter(): void {
        $bytes = "%PDF-1.7\nedited in Files";
        $file = $this->changedInFiles($bytes, hash('sha256', "%PDF-1.7\nas published"), ['registered-1', 'registered-2']);
        $confirmAfter = null;
        $this->documentMapper->expects($this->once())->method('setConfirmAfter')->willReturnCallback(function (int $c, int $d, int $at) use (&$confirmAfter): int {
            $this->assertTrue($this->inTransaction);
            $confirmAfter = [$c, $d, $at];
            return 1;
        });
        $this->evidence->method('has')->willReturn(false);
        $this->evidence->expects($this->once())->method('put')->with(self::COURSE, hash('sha256', $bytes), $this->anything(), strlen($bytes));
        $this->dues->expects($this->once())->method('createForVersion')->willReturnCallback(function (int $c, NoticeVersion $v): int {
            $this->assertTrue($this->inTransaction, 'new rounds with the version');
            return 1;
        });
        $this->audit->expects($this->once())->method('logComplianceEvent')->with(
            ComplianceEventTypes::NOTICE_VERSION_DETECTED,
            NoticeDocumentService::SYSTEM_ACTOR,
            $this->callback(static fn (array $c): bool => $c['reason'] === 'detected' && $c['version_no'] === 3 && $c['content_sha256'] === hash('sha256', $bytes)),
        );

        $this->assertSame(1, $this->service()->detectExternalChangesLocked($this->course()));

        $this->assertSame([self::COURSE, 7, self::NOW], $confirmAfter, 'every earlier confirmation stops counting');
        $v = $this->insertedVersions[0];
        $this->assertSame([3, 'detected', null, hash('sha256', $bytes), DocumentService::fileVersion($file)],
            [$v->getVersionNo(), $v->getReason(), $v->getPublishedBy(), $v->getContentSha256(), $v->getDocVersion()]);
        $this->assertSame([], $this->lockLog, 'the caller holds the lock; it is never taken again here');
        $this->assertSame([[self::COURSE, 7, 3, false]], $this->noted, 'a version found in Files rings the bells too');
    }

    public function testTheFileVersionOfTheLatestVersionIsNoChange(): void {
        $known = DocumentService::fileVersion($this->file(555, 'SHA1:changed'));
        $file = $this->changedInFiles('whatever', 'sha-of-latest', [], $known);
        $file->expects($this->never())->method('fopen');
        $this->evidence->expects($this->never())->method('put');
        $this->documentMapper->expects($this->never())->method('setConfirmAfter');
        $this->assertSame(0, $this->service()->detectExternalChangesLocked($this->course()));
    }

    /**
     * Codex review: v1 with bytes A, v2 with bytes B, then A restored in Files on a storage with
     * checksums. The file version is v1's again; matching it against every version kept the
     * restore silent, and a confirmation of A was shown as one of v2. Only the latest version's
     * file version means "unchanged": the restore is a new version.
     */
    public function testRestoringTheFileOfAnOlderVersionIsANewVersion(): void {
        $bytesA = "%PDF-1.7\nversion one";
        $known = DocumentService::fileVersion($this->file(555, 'SHA1:changed'));
        $this->changedInFiles($bytesA, hash('sha256', "%PDF-1.7\nversion two"), [$known], 'file-version-of-v2');
        $this->evidence->method('has')->willReturn(true);
        $this->documentMapper->expects($this->once())->method('setConfirmAfter')->willReturn(1);
        $this->dues->method('createForVersion')->willReturn(1);
        $this->assertSame(1, $this->service()->detectExternalChangesLocked($this->course()));
        $this->assertSame([3, hash('sha256', $bytesA)], [$this->insertedVersions[0]->getVersionNo(), $this->insertedVersions[0]->getContentSha256()]);
    }

    public function testTheSameBytesUnderANewFileVersionAreNoChange(): void {
        // a touch, or a storage that starts keeping checksums: nobody confirms again
        $bytes = "%PDF-1.7\nas published";
        $file = $this->changedInFiles($bytes, hash('sha256', $bytes), ['registered-before']);
        $this->documentMapper->expects($this->never())->method('setConfirmAfter');
        $remembered = [];
        $this->documentMapper->method('setNoticeSeenVersion')->willReturnCallback(function (int $c, int $d, string $dv) use (&$remembered): int {
            $remembered[] = [$c, $d, $dv];
            return 1;
        });
        $this->versionMapper->expects($this->never())->method('update'); // the versions are insert only
        $this->assertSame(0, $this->service()->detectExternalChangesLocked($this->course()));
        $this->assertSame([], $this->insertedVersions);
        $this->assertSame([[self::COURSE, 7, hash('sha256', hash('sha256', $bytes) . '|' . DocumentService::fileVersion($file))]], $remembered);
    }

    public function testAFileVersionSeenWithTheSameBytesIsNotReadAgain(): void {
        $file = $this->changedInFiles('never read', 'sha-of-latest', ['registered-before']);
        $this->documentMapper->method('noticeSeenVersion')->willReturn(hash('sha256', 'sha-of-latest|' . DocumentService::fileVersion($file)));
        $file->expects($this->never())->method('fopen');
        $this->documentMapper->expects($this->never())->method('setConfirmAfter');
        $this->assertSame(0, $this->service()->detectExternalChangesLocked($this->course()));
        $this->assertSame([], $this->insertedVersions);
    }

    public function testAFileVersionSeenUnderAnEarlierVersionIsReadAgain(): void {
        // seen while an older version was the latest; a newer one was published since, and the
        // file was put back to the old bytes: that is a change against the newer version
        $bytes = "%PDF-1.7\nthe old bytes";
        $file = $this->changedInFiles($bytes, hash('sha256', "%PDF-1.7\nthe newer version"), ['registered-before']);
        $this->documentMapper->method('noticeSeenVersion')->willReturn(hash('sha256', hash('sha256', $bytes) . '|' . DocumentService::fileVersion($file)));
        $this->documentMapper->method('setConfirmAfter')->willReturn(1);
        $this->dues->method('createForVersion')->willReturn(1);
        $this->assertSame(1, $this->service()->detectExternalChangesLocked($this->course()));
    }

    public function testAMissingFileIsLeftAlone(): void {
        $this->dues->method('currentVersions')->willReturn([7 => $this->version(1, 'sha')]);
        $this->documentService->method('resolveMaterialFile')->willThrowException(new NotFoundException('gone'));
        $this->documentMapper->expects($this->never())->method('setConfirmAfter');
        $this->assertSame(0, $this->service()->detectExternalChangesLocked($this->course()));
    }
}
