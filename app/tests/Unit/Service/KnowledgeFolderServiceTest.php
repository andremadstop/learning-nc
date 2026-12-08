<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\KnowledgeFolder;
use OCA\Learning\Service\ChunkingService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\KnowledgeFolderException;
use OCA\Learning\Service\KnowledgeFolderService;
use OCA\Learning\Service\RagImportService;
use OCA\Learning\Tests\Support\InMemoryKnowledgeFolderMapper;
use OCA\Learning\Tests\Support\InMemoryRagChunkMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\Files\Storage\IStorage;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Knowledge folders: what an index run writes, and which guards purge or keep it.
 * The mappers are in memory (tests/Support/InMemory*Mapper.php); Nextcloud's files are mocks.
 */
#[AllowMockObjectsWithoutExpectations]
final class KnowledgeFolderServiceTest extends TestCase {
    private const NOW = 1_760_000_000;
    private const COURSE = 8;
    private const OWNER = 'lead';

    private InMemoryKnowledgeFolderMapper $folders;
    private InMemoryRagChunkMapper $chunks;
    private CourseService&MockObject $courses;
    private IRootFolder&MockObject $root;
    private DocumentService&MockObject $documents;
    private IUserManager&MockObject $users;
    private Folder&MockObject $home;
    private Folder&MockObject $node;
    private IDBConnection&MockObject $db;
    private KnowledgeFolderService $service;
    private IShareManager&MockObject $shareManager;
    /** @var list<array{type: int, perm: int, with: string}> outgoing shares, offered for every node asked about */
    private array $outgoing = [];
    private int $now = self::NOW;
    private bool $isLead = true;
    private bool $userExists = true;
    private ?Node $resolved;
    private bool $pdf = true;
    private ?Folder $parentAsked = null;
    /** @var list<File> */
    private array $listing = [];
    /** @var array<int, list<array{type: int, perm: int, with: string}>> shares on the files inside, by file id */
    private array $childShares = [];
    /** @var array<int, string> file id => text its extraction returns */
    private array $texts = [];

    protected function setUp(): void {
        $this->folders = new InMemoryKnowledgeFolderMapper();
        $this->chunks = new InMemoryRagChunkMapper();
        $this->courses = $this->createMock(CourseService::class);
        $this->courses->method('isCourseLead')->willReturnCallback(fn(int $courseId, string $uid): bool => $this->isLead && $uid !== 'learner');
        $this->home = $this->createMock(Folder::class);
        $this->home->method('getPath')->willReturn('/lead/files');
        $this->home->method('isReadable')->willReturn(true);
        $this->node = $this->createMock(Folder::class);
        $this->node->method('getPath')->willReturn('/lead/files/Wiki');
        $this->node->method('getName')->willReturn('Wiki');
        $this->node->method('isReadable')->willReturn(true);
        $this->node->method('getOwner')->willReturn($this->user(self::OWNER));
        $this->node->method('getDirectoryListing')->willReturnCallback(fn(): array => $this->listing);
        $this->resolved = $this->node;
        $this->home->method('getFirstNodeById')->willReturnCallback(fn() => $this->resolved);
        $this->root = $this->createMock(IRootFolder::class);
        $this->root->method('getUserFolder')->willReturn($this->home);
        $this->documents = $this->createMock(DocumentService::class);
        $this->documents->method('isPdfTextExtractionAvailable')->willReturnCallback(fn(): bool => $this->pdf);
        $this->documents->method('extractTextFromContent')->willReturnCallback(fn(string $type, string $content): string => $content);
        $this->shareManager = $this->createMock(IShareManager::class);
        $this->shareManager->method('getSharesBy')->willReturnCallback(function ($uid, $type): array {
            $out = [];
            foreach ($this->outgoing as $o) {
                if ($o['type'] === $type) {
                    $share = $this->createMock(IShare::class);
                    $share->method('getPermissions')->willReturn($o['perm']);
                    $share->method('getSharedWith')->willReturn($o['with']);
                    $out[] = $share;
                }
            }
            return $out;
        });
        $this->shareManager->method('getSharesInFolder')->willReturnCallback(function (): array {
            $out = [];
            foreach ($this->childShares as $fileId => $list) {
                foreach ($list as $o) {
                    $share = $this->createMock(IShare::class);
                    $share->method('getPermissions')->willReturn($o['perm']);
                    $share->method('getSharedWith')->willReturn($o['with']);
                    $share->method('getShareType')->willReturn($o['type']);
                    $out[$fileId][] = $share;
                }
            }
            return $out;
        });
        $this->users = $this->createMock(IUserManager::class);
        $this->users->method('userExists')->willReturnCallback(fn(): bool => $this->userExists);
        $user = $this->createMock(IUser::class);
        $user->method('getDisplayName')->willReturn('Lea Lead');
        $this->users->method('get')->willReturn($user);
        $this->db = $this->createMock(IDBConnection::class);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn(): int => $this->now);
        $logger = $this->createMock(LoggerInterface::class);
        $this->service = new KnowledgeFolderService($this->folders, $this->chunks, $this->courses, $this->root, $this->documents,
            new ChunkingService($this->chunks, $logger), $this->db, $this->users, $time, $logger, $this->shareManager);
    }

    private function user(string $uid): IUser {
        $u = $this->createMock(IUser::class);
        $u->method('getUID')->willReturn($uid);
        return $u;
    }

    private function file(int $id, string $name, string $text = 'Zones isolate traffic by design.', int $size = 100, bool $readable = true, string $owner = self::OWNER): File {
        $f = $this->createMock(File::class);
        $f->method('getOwner')->willReturn($this->user($owner));
        $f->method('getId')->willReturn($id);
        $f->method('getName')->willReturn($name);
        $f->method('getSize')->willReturn($size);
        $f->method('isReadable')->willReturn($readable);
        $f->method('getContent')->willReturn($text);
        $f->method('getMTime')->willReturn(1_700_000_000);
        $f->method('getStorage')->willReturn($this->createMock(IStorage::class));
        return $f;
    }

    private function queued(): KnowledgeFolder {
        $f = $this->folders->add(self::COURSE, self::OWNER, 77, 'indexing');
        $f->setRequestedAt(self::NOW - 10);
        return $f;
    }

    private function seedChunks(KnowledgeFolder $f, int $count = 2): void {
        for ($i = 0; $i < $count; $i++) {
            $c = new \OCA\Learning\Db\RagChunk();
            $c->setCourseId(self::COURSE);
            $c->setKnowledgeFolderId((int)$f->getId());
            $c->setSourceType(RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER);
            $c->setText('old ' . $i);
            $this->chunks->insert($c);
        }
        $f->setChunkCount($count);
        $f->setFingerprint('old-fingerprint');
    }

    public function testChunksAreTaggedForTheTutorAndNothingElse(): void {
        $this->listing = [$this->file(11, 'zones.md', "# Zones\n\nZones isolate traffic by design, and a firewall sits between them.")];
        $f = $this->queued();

        $this->service->index($f, true);

        $rows = $this->chunks->ofFolder((int)$f->getId());
        $this->assertNotEmpty($rows);
        foreach ($rows as $c) {
            $this->assertSame('knowledge_folder', $c->getSourceType());
            $this->assertSame(RagImportService::KNOWLEDGE_FOLDER_DOCUMENT_ID, $c->getDocumentId());
            $this->assertNull($c->getUserId(), 'no user_id: not a contribution of the lead');
            $this->assertSame('approved', $c->getStatus());
            $this->assertSame((int)$f->getId(), $c->getKnowledgeFolderId());
            $this->assertSame('zones.md', $c->getSourceFile(), 'the base name only, never a path');
            $this->assertSame(self::COURSE, $c->getCourseId());
            $this->assertGreaterThan(0, $c->getTokenCount());
        }
        $this->assertSame('Zones', $rows[0]->getChapter());
        $this->assertSame('ok', $f->getStatus());
        $this->assertNull($f->getErrorCode());
        $this->assertSame(count($rows), $f->getChunkCount());
        $this->assertSame(1, $f->getFileCount());
        $this->assertSame(self::NOW, $f->getLastIndexedAt());
        $this->assertNotNull($f->getFingerprint());
        $this->assertLessThanOrEqual(16, strlen(RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER));
    }

    public function testSkipsOversizeUnsupportedUnreadableAndSubfolderContents(): void {
        $subfolder = $this->createMock(Folder::class);
        $this->listing = [
            $this->file(11, 'ok.md'),
            $this->file(12, 'huge.md', 'x', KnowledgeFolderService::MAX_FILE_BYTES + 1),
            $this->file(13, 'notes.txt'),
            $this->file(14, 'viewonly.md', 'Secret text that must not be redistributed.', 100, false),
            $subfolder,
        ];
        $subfolder->expects($this->never())->method('getDirectoryListing');
        $f = $this->queued();

        $this->service->index($f, true);

        $this->assertSame(['ok.md'], array_values(array_unique(array_map(static fn($c) => $c->getSourceFile(), $this->chunks->ofFolder((int)$f->getId())))));
        $this->assertSame(1, $f->getFileCount());
        $this->assertSame(3, $f->getSkippedCount());
    }

    public function testUnchangedFingerprintDoesNotRewriteAChangedOneSwaps(): void {
        $this->listing = [$this->file(11, 'a.md', 'First version of the text about zones.')];
        $f = $this->queued();
        $this->service->index($f, true);
        $firstIds = array_map(static fn($c) => $c->getId(), $this->chunks->ofFolder((int)$f->getId()));
        $f->setStatus('indexing');

        $this->service->index($f, false);

        $this->assertSame($firstIds, array_map(static fn($c) => $c->getId(), $this->chunks->ofFolder((int)$f->getId())), 'nothing rewritten');
        $this->assertSame('ok', $f->getStatus());

        // The same listing with other content: the file version differs, so does the fingerprint.
        $changed = $this->createMock(File::class);
        $changed->method('getOwner')->willReturn($this->user(self::OWNER));
        $changed->method('getId')->willReturn(11);
        $changed->method('getName')->willReturn('a.md');
        $changed->method('getSize')->willReturn(200);
        $changed->method('isReadable')->willReturn(true);
        $changed->method('getContent')->willReturn('Second version of the text about zones.');
        $changed->method('getMTime')->willReturn(1_700_009_999);
        $changed->method('getStorage')->willReturn($this->createMock(IStorage::class));
        $this->listing = [$changed];
        $f->setStatus('indexing');

        $this->service->index($f, false);

        $rows = $this->chunks->ofFolder((int)$f->getId());
        $this->assertCount(1, $rows, 'old chunks replaced, not added to');
        $this->assertStringContainsString('Second version', $rows[0]->getText());
        $this->assertNotContains($rows[0]->getId(), $firstIds);
    }

    public function testForceRebuildsEvenWhenNothingChanged(): void {
        $this->listing = [$this->file(11, 'a.md')];
        $f = $this->queued();
        $this->service->index($f, true);
        $firstIds = array_map(static fn($c) => $c->getId(), $this->chunks->ofFolder((int)$f->getId()));
        $f->setStatus('indexing');

        $this->service->index($f, true);

        $this->assertNotSame($firstIds, array_map(static fn($c) => $c->getId(), $this->chunks->ofFolder((int)$f->getId())));
    }

    public function testRemovingTheRowMidRunInsertsNoOrphans(): void {
        $f = $this->queued();
        // The lead removes the folder while the file is being read.
        $removing = $this->createMock(File::class);
        $removing->method('getOwner')->willReturn($this->user(self::OWNER));
        $removing->method('getId')->willReturn(11);
        $removing->method('getName')->willReturn('a.md');
        $removing->method('getSize')->willReturn(100);
        $removing->method('isReadable')->willReturn(true);
        $removing->method('getMTime')->willReturn(1);
        $removing->method('getStorage')->willReturn($this->createMock(IStorage::class));
        $removing->method('getContent')->willReturnCallback(function () use ($f): string {
            $this->folders->delete($f);
            return 'Text of the file that is read after the folder was removed.';
        });
        $this->listing = [$removing];

        $this->service->index($f, true);

        $this->assertSame([], $this->chunks->rows);
    }

    public function testTheCapsSetTruncated(): void {
        $files = [];
        for ($i = 0; $i < KnowledgeFolderService::MAX_FILES_PER_FOLDER + 5; $i++) {
            $files[] = $this->file(100 + $i, sprintf('f%03d.md', $i), 'Text of file ' . $i . ' about zones.');
        }
        $this->listing = $files;
        $f = $this->queued();

        $this->service->index($f, true);

        $this->assertSame('truncated', $f->getErrorCode());
        $this->assertSame('ok', $f->getStatus());
        $this->assertSame(KnowledgeFolderService::MAX_FILES_PER_FOLDER, $f->getFileCount());
    }

    public function testNoTextIsANoticeNotAnError(): void {
        $this->listing = [$this->file(11, 'empty.md', "   \n\n  ")];
        $f = $this->queued();

        $this->service->index($f, true);

        $this->assertSame('ok', $f->getStatus());
        $this->assertSame('no_text', $f->getErrorCode());
        $this->assertSame(0, $f->getChunkCount());
    }

    public function testPdfsAreSkippedWithANoticeWhenPdftotextIsMissing(): void {
        $this->pdf = false;
        $this->listing = [$this->file(11, 'scan.pdf'), $this->file(12, 'ok.md')];
        $f = $this->queued();

        $this->service->index($f, true);

        $this->assertSame('ok', $f->getStatus());
        $this->assertSame('pdf_unavailable', $f->getErrorCode());
        $this->assertSame(1, $f->getSkippedCount());
        $this->assertSame(['ok.md'], array_values(array_unique(array_map(static fn($c) => $c->getSourceFile(), $this->chunks->rows))));
    }

    public function testAnExtractionErrorSkipsTheFileOnly(): void {
        $this->documents = $this->createMock(DocumentService::class);
        $this->documents->method('isPdfTextExtractionAvailable')->willReturn(true);
        $this->documents->method('extractTextFromContent')->willReturnCallback(static function (string $type, string $content): string {
            if ($content === 'BROKEN') {
                throw new \RuntimeException('pdftotext failed');
            }
            return $content;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $service = new KnowledgeFolderService($this->folders, $this->chunks, $this->courses, $this->root, $this->documents,
            new ChunkingService($this->chunks, $logger), $this->db, $this->users, $time, $logger, $this->shareManager);
        $this->listing = [$this->file(11, 'broken.pdf', 'BROKEN'), $this->file(12, 'ok.md')];
        $f = $this->queued();

        $service->index($f, true);

        $this->assertSame('ok', $f->getStatus());
        $this->assertSame(1, $f->getSkippedCount());
        $this->assertSame(1, $f->getFileCount());
    }

    /** @return array<string, array{0: string}> */
    public static function purgingGuards(): array {
        return [
            'owner is no lead any more' => ['owner_not_lead'],
            'owner account is gone' => ['owner_missing'],
            'folder is gone or unreadable' => ['access_lost'],
            'folder is not a folder' => ['not_a_folder'],
            'folder is the home root' => ['home_root'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('purgingGuards')]
    public function testALostGuardPurgesTheChunks(string $case): void {
        $expected = match ($case) {
            'owner_not_lead' => 'owner_not_lead',
            'owner_missing' => 'owner_missing',
            default => 'access_lost',
        };
        match ($case) {
            'owner_not_lead' => $this->isLead = false,
            'owner_missing' => $this->userExists = false,
            'access_lost' => $this->resolved = null,
            'not_a_folder' => $this->resolved = $this->createMock(File::class),
            'home_root' => $this->resolved = $this->home,
        };
        $f = $this->queued();
        $this->seedChunks($f);
        $this->listing = [$this->file(11, 'a.md')];

        $this->service->index($f, true);

        $this->assertSame([], $this->chunks->ofFolder((int)$f->getId()));
        $this->assertSame('error', $f->getStatus());
        $this->assertSame($expected, $f->getErrorCode());
        $this->assertSame(0, $f->getChunkCount());
        $this->assertNull($f->getFingerprint(), 'a later good run must rebuild');
    }

    public function testAnUnreadableFolderPurges(): void {
        $unreadable = $this->createMock(Folder::class);
        $unreadable->method('isReadable')->willReturn(false);
        $unreadable->method('getPath')->willReturn('/lead/files/Wiki');
        $this->resolved = $unreadable;
        $f = $this->queued();
        $this->seedChunks($f);

        $this->service->index($f, true);

        $this->assertSame([], $this->chunks->rows);
        $this->assertSame('access_lost', $f->getErrorCode());
    }

    public function testAnotherFailureKeepsTheChunksAndSaysIndexFailed(): void {
        $f = $this->queued();
        $this->seedChunks($f);
        $this->home = $this->createMock(Folder::class);
        $this->home->method('getFirstNodeById')->willThrowException(new \RuntimeException('Storage not available'));
        $this->root = $this->createMock(IRootFolder::class);
        $this->root->method('getUserFolder')->willReturn($this->home);
        $logger = $this->createMock(LoggerInterface::class);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $service = new KnowledgeFolderService($this->folders, $this->chunks, $this->courses, $this->root, $this->documents,
            new ChunkingService($this->chunks, $logger), $this->db, $this->users, $time, $logger, $this->shareManager);

        $service->index($f, true);

        $this->assertCount(2, $this->chunks->ofFolder((int)$f->getId()), 'kept: a storage hiccup is no revocation');
        $this->assertSame('error', $f->getStatus());
        $this->assertSame('index_failed', $f->getErrorCode());
    }

    public function testAccessCheckPurgesWhenTheLeadLostTheRoleAndDoesNotListFiles(): void {
        $f = $this->folders->add(self::COURSE, self::OWNER, 77, 'ok');
        $this->seedChunks($f);
        $this->isLead = false;

        $this->service->accessCheck($f);

        $this->assertSame([], $this->chunks->rows);
        $this->assertSame('owner_not_lead', $f->getErrorCode());
        $this->assertSame(self::NOW, $f->getLastCheckedAt());
    }

    public function testAccessCheckThatPassesOnlyStampsTheCheckAndRequeuesAFailedFolder(): void {
        $ok = $this->folders->add(self::COURSE, self::OWNER, 77, 'ok');
        $this->seedChunks($ok);
        $this->node->expects($this->never())->method('getDirectoryListing');

        $this->service->accessCheck($ok);

        $this->assertSame('ok', $ok->getStatus());
        $this->assertSame(self::NOW, $ok->getLastCheckedAt());
        $this->assertCount(2, $this->chunks->ofFolder((int)$ok->getId()));

        $failed = $this->folders->add(self::COURSE, self::OWNER, 78, 'error');
        $failed->setErrorCode('access_lost');
        $this->service->accessCheck($failed);
        $this->assertSame('queued', $failed->getStatus(), 'access is back: rebuild');
        $this->assertNull($failed->getFingerprint());
    }

    public function testALeadWhoLostAccessCannotGetAFolderIndexedByReAddingIt(): void {
        $this->isLead = false;
        $f = $this->queued();
        $this->listing = [$this->file(11, 'a.md')];

        $this->service->index($f, true);

        $this->assertSame([], $this->chunks->rows);
        $this->assertSame('owner_not_lead', $f->getErrorCode());
    }

    public function testCreateStoresOnlyTheFileIdOfAReadableFolderAndQueuesIt(): void {
        $projection = $this->service->create(self::COURSE, self::OWNER, 4711);

        $row = array_values($this->folders->rows)[0];
        $this->assertSame(4711, $row->getFileId());
        $this->assertSame(self::OWNER, $row->getOwnerUid());
        $this->assertSame('queued', $row->getStatus());
        $this->assertSame(self::NOW, $row->getRequestedAt());
        $this->assertSame('Wiki', $row->getFolderName());
        $this->assertSame('Lea Lead', $projection['owner_display_name']);
        $this->assertTrue($projection['owned_by_me']);
        foreach (['file_id', 'path', 'text', 'owner_uid', 'fingerprint'] as $leak) {
            $this->assertArrayNotHasKey($leak, $projection);
        }
    }

    public function testCreateAnswersTheSame404ForEveryNodeThatIsNotAnAssignableFolder(): void {
        $bodies = [];
        $unreadable = $this->createMock(Folder::class);
        $unreadable->method('isReadable')->willReturn(false);
        $cases = ['missing' => null, 'a file' => $this->createMock(File::class), 'unreadable folder' => $unreadable];
        foreach ($cases as $label => $node) {
            $this->resolved = $node;
            try {
                $this->service->create(self::COURSE, self::OWNER, 4711);
                $this->fail("$label was accepted");
            } catch (KnowledgeFolderException $e) {
                $bodies[$label] = [$e->httpStatus, $e->errorCode];
            }
        }
        $this->assertSame(['missing' => [404, 'folder_not_found'], 'a file' => [404, 'folder_not_found'], 'unreadable folder' => [404, 'folder_not_found']], $bodies);
        $this->assertSame(0, $this->folders->inserts);
    }

    public function testCreateRefusesTheHomeFolderDuplicatesAndTheEleventhFolder(): void {
        $this->resolved = $this->home;
        $this->assertRefused(400, 'home_folder', fn() => $this->service->create(self::COURSE, self::OWNER, 5));
        $this->resolved = $this->node;
        $this->assertRefused(400, 'invalid_file_id', fn() => $this->service->create(self::COURSE, self::OWNER, 0));
        $this->assertRefused(400, 'invalid_file_id', fn() => $this->service->create(self::COURSE, self::OWNER, -1));

        $this->service->create(self::COURSE, self::OWNER, 100);
        $this->assertRefused(409, 'already_assigned', fn() => $this->service->create(self::COURSE, self::OWNER, 100));

        for ($i = 1; $i < KnowledgeFolderService::MAX_FOLDERS_PER_COURSE; $i++) {
            $this->service->create(self::COURSE, self::OWNER, 200 + $i);
        }
        $this->assertSame(10, $this->folders->countByCourse(self::COURSE));
        $this->assertRefused(400, 'limit_reached', fn() => $this->service->create(self::COURSE, self::OWNER, 999));
    }

    public function testRemoveDeletesTheFolderAndOnlyItsChunksAndChecksTheCourse(): void {
        $a = $this->folders->add(self::COURSE, self::OWNER, 1, 'ok');
        $b = $this->folders->add(self::COURSE, self::OWNER, 2, 'ok');
        $other = $this->folders->add(99, self::OWNER, 3, 'ok');
        $this->seedChunks($a, 3);
        $this->seedChunks($b, 2);

        $this->assertRefused(404, 'folder_not_found', fn() => $this->service->remove(self::COURSE, (int)$other->getId()));
        $this->assertArrayHasKey((int)$other->getId(), $this->folders->rows, 'a folder of another course is untouched');

        $deleted = $this->service->remove(self::COURSE, (int)$a->getId());

        $this->assertSame(3, $deleted);
        $this->assertArrayNotHasKey((int)$a->getId(), $this->folders->rows);
        $this->assertCount(2, $this->chunks->ofFolder((int)$b->getId()));
    }

    public function testReindexQueuesAndClearsTheFingerprintButLeavesARunningFolderAlone(): void {
        $ok = $this->folders->add(self::COURSE, self::OWNER, 1, 'ok');
        $ok->setFingerprint('abc');
        $running = $this->folders->add(self::COURSE, self::OWNER, 2, 'indexing');
        $running->setFingerprint('def');

        $p = $this->service->requestReindex(self::COURSE, (int)$ok->getId(), 'co-lead');
        $this->assertSame('queued', $p['status']);
        $this->assertFalse($p['owned_by_me']);
        $this->assertNull($ok->getFingerprint());
        $this->assertSame(self::NOW, $ok->getRequestedAt());

        $p = $this->service->requestReindex(self::COURSE, (int)$running->getId(), self::OWNER);
        $this->assertSame('indexing', $p['status']);
        $this->assertSame('def', $running->getFingerprint());
        $this->assertSame(0, $running->getRequestedAt() ?? 0);

        $this->assertRefused(404, 'folder_not_found', fn() => $this->service->requestReindex(77, (int)$ok->getId(), self::OWNER));
    }

    private function assertRefused(int $status, string $code, callable $call): void {
        try {
            $call();
            $this->fail('expected ' . $code);
        } catch (KnowledgeFolderException $e) {
            $this->assertSame([$status, $code], [$e->httpStatus, $e->errorCode]);
        }
    }

    /** @return array<string, array{0: int, 1: int, 2: string}> */
    public static function writableShares(): array {
        return [
            'group share with edit' => [IShare::TYPE_GROUP, 15, 'class'],
            'link share with edit' => [IShare::TYPE_LINK, 7, ''],
            'share with edit to a learner' => [IShare::TYPE_USER, 3, 'learner'],
            'create-only share' => [IShare::TYPE_USER, 4, 'learner'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writableShares')]
    public function testAFolderOthersCanWriteIntoIsNotIndexedAndPurgesWhatWasThere(int $type, int $perm, string $with): void {
        $this->outgoing = [['type' => $type, 'perm' => $perm, 'with' => $with]];
        $this->listing = [$this->file(11, 'a.md')];
        $f = $this->queued();
        $this->seedChunks($f);

        $this->service->index($f, true);

        $this->assertSame([], $this->chunks->rows, 'a learner could have planted the file: fail closed');
        $this->assertSame('error', $f->getStatus());
        $this->assertSame('writable_by_others', $f->getErrorCode());
    }

    public function testReadOnlySharesAndCoLeadEditSharesDoNotBlockIndexing(): void {
        $this->outgoing = [
            ['type' => IShare::TYPE_GROUP, 'perm' => 1, 'with' => 'class'],
            ['type' => IShare::TYPE_LINK, 'perm' => 17, 'with' => ''],
            ['type' => IShare::TYPE_USER, 'perm' => 15, 'with' => 'colead'],
        ];
        $this->listing = [$this->file(11, 'a.md')];
        $f = $this->queued();

        $this->service->index($f, true);

        $this->assertSame('ok', $f->getStatus());
        $this->assertCount(1, $this->chunks->rows);
    }

    public function testAnEditShareOnAParentFolderBlocksToo(): void {
        $parent = $this->createMock(Folder::class);
        $parent->method('getPath')->willReturn('/lead/files/Class');
        $this->node->method('getParent')->willReturn($parent);
        $this->shareManager = $this->createMock(IShareManager::class);
        $this->shareManager->method('getSharesBy')->willReturnCallback(function ($uid, $type, $path): array {
            if ($type !== IShare::TYPE_GROUP || $path !== $this->parentAsked) {
                return [];
            }
            $share = $this->createMock(IShare::class);
            $share->method('getPermissions')->willReturn(15);
            $share->method('getSharedWith')->willReturn('class');
            return [$share];
        });
        $this->parentAsked = $parent;
        $logger = $this->createMock(LoggerInterface::class);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $service = new KnowledgeFolderService($this->folders, $this->chunks, $this->courses, $this->root, $this->documents,
            new ChunkingService($this->chunks, $logger), $this->db, $this->users, $time, $logger, $this->shareManager);
        $this->listing = [$this->file(11, 'a.md')];
        $f = $this->queued();

        $service->index($f, true);

        $this->assertSame('writable_by_others', $f->getErrorCode());
        $this->assertSame([], $this->chunks->rows);
    }

    public function testCreateRefusesAFolderOthersCanWriteInto(): void {
        $this->outgoing = [['type' => IShare::TYPE_GROUP, 'perm' => 15, 'with' => 'class']];

        try {
            $this->service->create(self::COURSE, self::OWNER, 4711);
            $this->fail('expected writable_by_others');
        } catch (KnowledgeFolderException $e) {
            $this->assertSame('writable_by_others', $e->errorCode);
        }
        $this->assertSame([], $this->folders->rows);
    }

    private function incoming(?string $ownerUid, int $perm, string $name = 'Shared'): Folder {
        $folder = $this->createMock(Folder::class);
        $folder->method('getPath')->willReturn('/lead/files/' . $name);
        $folder->method('getName')->willReturn($name);
        $folder->method('isReadable')->willReturn(true);
        $folder->method('getOwner')->willReturn($ownerUid === null ? null : $this->user($ownerUid));
        $folder->method('getPermissions')->willReturn($perm);
        return $folder;
    }

    /** @return array<string, array{0: ?string, 1: int}> */
    public static function foreignOwners(): array {
        return [
            'edit rights from a learner' => ['learner', 31],
            'read-only from a learner: its owner can always write' => ['learner', 1],
            'group folder, read-only for the lead' => [null, 1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignOwners')]
    public function testAnIncomingFolderOfSomebodyWhoDoesNotLeadTheCourseIsRefused(?string $ownerUid, int $perm): void {
        $this->resolved = $this->incoming($ownerUid, $perm);
        try {
            $this->service->create(self::COURSE, self::OWNER, 4711);
            $this->fail('expected writable_by_others');
        } catch (KnowledgeFolderException $e) {
            $this->assertSame('writable_by_others', $e->errorCode);
        }
        $this->assertSame([], $this->folders->rows);
    }

    public function testAFolderOfACoLeadIsRefusedBecauseItsParentsAndSharesLiveInHisTree(): void {
        $this->resolved = $this->incoming('colead', 1);
        $this->expectException(KnowledgeFolderException::class);
        $this->expectExceptionMessage('writable_by_others');
        $this->service->create(self::COURSE, self::OWNER, 4712);
    }

    private function mounted(string $type): MockObject&IMountPoint {
        $m = $this->createMock(IMountPoint::class);
        $m->method('getMountType')->willReturn($type);
        return $m;
    }

    /** @return array<string, array{0: string}> */
    public static function foreignMounts(): array {
        return ['group folder' => ['group'], 'external storage' => ['external'], 'external session' => ['external-session'], 'incoming share' => ['shared']];
    }

    /** The mounting user is the "owner" there, so only the mount type tells. */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignMounts')]
    public function testAFolderOnAGroupFolderOrExternalMountIsRefusedEvenWhenTheLeadIsItsOwner(string $mountType): void {
        $folder = $this->createMock(Folder::class);
        $folder->method('getPath')->willReturn('/lead/files/Team');
        $folder->method('getName')->willReturn('Team');
        $folder->method('isReadable')->willReturn(true);
        $folder->method('getOwner')->willReturn($this->user(self::OWNER));
        $folder->method('getMountPoint')->willReturn($this->mounted($mountType));
        $this->resolved = $folder;

        $this->expectException(KnowledgeFolderException::class);
        $this->expectExceptionMessage('writable_by_others');
        $this->service->create(self::COURSE, self::OWNER, 4711);
    }

    public function testAFileOnAForeignMountInsideIsSkippedAndCounted(): void {
        $moved = $this->file(12, 'moved.md', 'Planted text.');
        $moved->method('getMountPoint')->willReturn($this->mounted('shared'));
        $this->listing = [$this->file(11, 'mine.md'), $moved];
        $f = $this->queued();

        $this->service->index($f, true);

        $this->assertSame(1, $f->getFileCount());
        $this->assertSame(1, $f->getSkippedCount());
    }

    /** @return array<string, array{0: int, 1: int, 2: string}> */
    public static function writableFileShares(): array {
        return [
            'user with edit' => [IShare::TYPE_USER, 3, 'learner'],
            'group with edit' => [IShare::TYPE_GROUP, 15, 'class'],
            'link with upload/edit' => [IShare::TYPE_LINK, 7, ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writableFileShares')]
    public function testAnEditShareOnAFileInsideBlocksAndPurges(int $type, int $perm, string $with): void {
        $this->childShares = [11 => [['type' => $type, 'perm' => $perm, 'with' => $with]]];
        $this->listing = [$this->file(11, 'a.md')];
        $f = $this->queued();
        $this->seedChunks($f);

        $this->service->index($f, true);

        $this->assertSame([], $this->chunks->rows);
        $this->assertSame('writable_by_others', $f->getErrorCode());
    }

    public function testReadOnlyAndCoLeadSharesOnFilesInsideDoNotBlock(): void {
        $this->childShares = [11 => [
            ['type' => IShare::TYPE_LINK, 'perm' => 1, 'with' => ''],
            ['type' => IShare::TYPE_USER, 'perm' => 15, 'with' => 'colead'],
        ]];
        $this->listing = [$this->file(11, 'a.md')];
        $f = $this->queued();

        $this->service->index($f, true);

        $this->assertSame('ok', $f->getStatus());
        $this->assertCount(1, $this->chunks->rows);
    }

    public function testAFileOwnedByANonLeadIsSkippedAndCounted(): void {
        // A learner's file the lead moved into the folder: writable for the learner.
        // A co-lead's file too: his own shares of it are not visible from here.
        $this->listing = [$this->file(11, 'mine.md'), $this->file(12, 'moved.md', 'Planted text.', 100, true, 'learner'),
            $this->file(13, 'co.md', 'Co-lead text.', 100, true, 'colead')];
        $f = $this->queued();

        $this->service->index($f, true);

        $files = array_values(array_unique(array_map(static fn($c) => $c->getSourceFile(), $this->chunks->ofFolder((int)$f->getId()))));
        sort($files);
        $this->assertSame(['mine.md'], $files);
        $this->assertSame(1, $f->getFileCount());
        $this->assertSame(2, $f->getSkippedCount());
    }

    public function testAThrowingCourseLookupKeepsTheChunksInsteadOfPurging(): void {
        $this->courses = $this->createMock(CourseService::class);
        $this->courses->method('isCourseLead')->willThrowException(new \RuntimeException('database timeout'));
        $logger = $this->createMock(LoggerInterface::class);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $service = new KnowledgeFolderService($this->folders, $this->chunks, $this->courses, $this->root, $this->documents,
            new ChunkingService($this->chunks, $logger), $this->db, $this->users, $time, $logger, $this->shareManager);
        $f = $this->queued();
        $this->seedChunks($f);

        $service->index($f, true);
        $this->assertCount(2, $this->chunks->ofFolder((int)$f->getId()), 'an outage is no revocation');
        $this->assertSame('index_failed', $f->getErrorCode());

        $f2 = $this->folders->add(self::COURSE, self::OWNER, 78, 'ok');
        $this->seedChunks($f2);
        $service->accessCheck($f2);
        $this->assertCount(2, $this->chunks->ofFolder((int)$f2->getId()));
        $this->assertSame('ok', $f2->getStatus());
    }

    public function testASwapDoesNotBringBackChunksAPurgeRemovedMeanwhile(): void {
        $this->listing = [$this->file(11, 'a.md')];
        $f = $this->queued();
        // Another worker's access check purged the folder while this run was extracting.
        $this->documents = $this->createMock(DocumentService::class);
        $this->documents->method('isPdfTextExtractionAvailable')->willReturn(true);
        $this->documents->method('extractTextFromContent')->willReturnCallback(function (string $type, string $content) use ($f): string {
            $f->setStatus('error');
            $f->setErrorCode('access_lost');
            return $content;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $service = new KnowledgeFolderService($this->folders, $this->chunks, $this->courses, $this->root, $this->documents,
            new ChunkingService($this->chunks, $logger), $this->db, $this->users, $time, $logger, $this->shareManager);

        $service->index($f, true);

        $this->assertSame([], $this->chunks->rows);
        $this->assertSame('access_lost', $f->getErrorCode());
    }

    public function testPdfsSkippedForWantOfPdftotextAreRetriedOnceItIsInstalledWithoutForce(): void {
        $this->listing = [$this->file(11, 'a.md'), $this->file(12, 'b.pdf')];
        $this->pdf = false;
        $f = $this->queued();
        $this->service->index($f, true);
        $this->assertSame('pdf_unavailable', $f->getErrorCode());
        $this->assertSame(1, $f->getFileCount());
        $f->setStatus('indexing');

        $this->service->index($f, false); // same fingerprint, still no pdftotext: unchanged path
        $this->assertSame('pdf_unavailable', $f->getErrorCode());
        $f->setStatus('indexing');

        $this->pdf = true;
        $this->service->index($f, false);

        $this->assertNull($f->getErrorCode());
        $this->assertSame(2, $f->getFileCount(), 'the PDF is indexed now');
    }

    public function testReindexOfAnAlreadyQueuedFolderKeepsItsPlaceInTheQueue(): void {
        $f = $this->folders->add(self::COURSE, self::OWNER, 77, 'queued');
        $f->setRequestedAt(self::NOW - 5000);
        $this->now = self::NOW;

        $this->service->requestReindex(self::COURSE, (int)$f->getId(), self::OWNER);

        $this->assertSame(self::NOW - 5000, $f->getRequestedAt());
        $this->assertSame('queued', $f->getStatus());
    }
}
