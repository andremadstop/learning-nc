<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCA\Learning\Db\KnowledgeFolder;
use OCA\Learning\Db\KnowledgeFolderMapper;
use OCA\Learning\Db\RagChunk;
use OCA\Learning\Db\RagChunkMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IShareOwnerlessMount;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Nextcloud folders a course lead assigned to the voice tutor.
 *
 * The files are indexed in the background with the file permissions of the lead who assigned the
 * folder (owner_uid), re-checked on every run: the lead's CURRENT access is the authority for the
 * content. Chunks live in learning_rag_chunks (source_type knowledge_folder, tagged with the folder
 * id) and are read only by the tutor (RagChunkMapper::searchByKeywords $includeKnowledgeFolders).
 * Learners never see the folder, its path or its files; the tutor shows excerpts with the file's
 * base name and no link.
 */
class KnowledgeFolderService {
    public const MAX_FOLDERS_PER_COURSE = 10;
    public const MAX_FILES_PER_FOLDER = 100;
    public const MAX_CHUNKS_PER_FOLDER = 2000;
    public const MAX_FILE_BYTES = RagImportService::MAX_FILE_BYTES;
    public const ACCESS_CHECK_SECONDS = 3600;
    public const REINDEX_SECONDS = 86400;
    public const STALE_CLAIM_SECONDS = 3600;

    /** OCP\Constants::PERMISSION_UPDATE | PERMISSION_CREATE | PERMISSION_DELETE. */
    private const WRITE_PERMISSIONS = 2 | 4 | 8;
    private const MAX_PARENT_DEPTH = 30;
    /**
     * Mount types whose writers cannot be listed here, treated as writable by others: group folders,
     * external storages and incoming shares (the tree of the real owner is not walked here).
     */
    private const FOREIGN_MOUNT_TYPES = ['group', 'external', 'external-session', 'shared'];

    public const STATUS_QUEUED = 'queued';
    public const STATUS_INDEXING = 'indexing';
    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    public function __construct(
        private KnowledgeFolderMapper $folders,
        private RagChunkMapper $chunks,
        private CourseService $courses,
        private IRootFolder $rootFolder,
        private DocumentService $documents,
        private ChunkingService $chunker,
        private IDBConnection $db,
        private IUserManager $users,
        private ITimeFactory $time,
        private LoggerInterface $logger,
        private IShareManager $shares,
    ) {
    }

    // -------------------------------------------------------------------------
    // Used by the controller
    // -------------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function list(int $courseId, string $viewerUid): array {
        return array_map(fn(KnowledgeFolder $f): array => $this->project($f, $viewerUid), $this->folders->findByCourse($courseId));
    }

    /**
     * @return array<string, mixed>
     * @throws KnowledgeFolderException
     */
    public function create(int $courseId, string $uid, int $fileId): array {
        if ($fileId <= 0) {
            throw new KnowledgeFolderException('invalid_file_id', 400);
        }
        $userFolder = $this->rootFolder->getUserFolder($uid);
        // Missing, a file, unreadable or somebody else's: one answer, so the response is no
        // oracle for which file ids exist.
        try {
            $node = $userFolder->getFirstNodeById($fileId);
        } catch (\Throwable) {
            $node = null;
        }
        if (!$node instanceof Folder || !$node->isReadable()) {
            throw new KnowledgeFolderException('folder_not_found', 404);
        }
        if ($node->getPath() === $userFolder->getPath()) {
            throw new KnowledgeFolderException('home_folder', 400);
        }
        $this->assertNotWritableByOthers($node, $userFolder, $uid, $courseId);
        if ($this->folders->findByCourseAndFileId($courseId, $fileId) !== null) {
            throw new KnowledgeFolderException('already_assigned', 409);
        }
        if ($this->folders->countByCourse($courseId) >= self::MAX_FOLDERS_PER_COURSE) {
            throw new KnowledgeFolderException('limit_reached', 400);
        }

        $now = $this->time->getTime();
        $f = new KnowledgeFolder();
        $f->setCourseId($courseId);
        $f->setOwnerUid($uid);
        $f->setFileId($fileId);
        $f->setFolderName(mb_substr($node->getName(), 0, 255));
        $f->setStatus(self::STATUS_QUEUED);
        $f->setChunkCount(0);
        $f->setFileCount(0);
        $f->setSkippedCount(0);
        $f->setRequestedAt($now);
        $f->setCreatedAt($now);
        $f->setUpdatedAt($now);
        $f = $this->folders->insert($f);
        return $this->project($f, $uid);
    }

    /**
     * Remove a folder and its chunks in one transaction.
     *
     * @return int number of chunks deleted
     * @throws KnowledgeFolderException 404 when the folder is not of this course
     */
    public function remove(int $courseId, int $folderId): int {
        $f = $this->ownedByCourse($courseId, $folderId);
        $this->db->beginTransaction();
        try {
            $deleted = $this->chunks->deleteByKnowledgeFolder((int)$f->getId(), $courseId);
            $this->folders->delete($f);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $deleted;
    }

    /**
     * Queue a rebuild. Idempotent while a run is in progress. Indexing always uses the OWNER's
     * permissions, so a lead asking for it escalates nothing.
     *
     * @return array<string, mixed>
     * @throws KnowledgeFolderException
     */
    public function requestReindex(int $courseId, int $folderId, string $viewerUid): array {
        $f = $this->ownedByCourse($courseId, $folderId);
        if ($f->getStatus() !== self::STATUS_INDEXING) {
            $now = $this->time->getTime();
            // An already queued folder keeps its place: repeated clicks must not push it back.
            if ($f->getStatus() !== self::STATUS_QUEUED || $f->getRequestedAt() === null) {
                $f->setRequestedAt($now);
            }
            $f->setStatus(self::STATUS_QUEUED);
            $f->setFingerprint(null);
            $f->setUpdatedAt($now);
            $f = $this->folders->update($f);
        }
        return $this->project($f, $viewerUid);
    }

    /**
     * The view for course leads: no path, no file id, no chunk text.
     *
     * @return array<string, mixed>
     */
    public function project(KnowledgeFolder $f, string $viewerUid): array {
        $owner = $this->users->get($f->getOwnerUid());
        return [
            'id' => (int)$f->getId(),
            'folder_name' => $f->getFolderName(),
            'owner_display_name' => $owner !== null ? $owner->getDisplayName() : $f->getOwnerUid(),
            'owned_by_me' => $f->getOwnerUid() === $viewerUid,
            'status' => $f->getStatus(),
            'error_code' => $f->getErrorCode(),
            'chunk_count' => $f->getChunkCount(),
            'file_count' => $f->getFileCount(),
            'skipped_count' => $f->getSkippedCount(),
            'last_indexed_at' => $f->getLastIndexedAt(),
            'created_at' => $f->getCreatedAt(),
        ];
    }

    private function ownedByCourse(int $courseId, int $folderId): KnowledgeFolder {
        try {
            $f = $this->folders->findById($folderId);
        } catch (DoesNotExistException) {
            throw new KnowledgeFolderException('folder_not_found', 404);
        }
        if ($f->getCourseId() !== $courseId) {
            throw new KnowledgeFolderException('folder_not_found', 404);
        }
        return $f;
    }

    // -------------------------------------------------------------------------
    // Used by the job
    // -------------------------------------------------------------------------

    /**
     * The guards of every run: the course exists and the owner still leads it, the owner account
     * exists, and the folder is still a readable folder in the owner's files.
     *
     * @throws KnowledgeFolderException with a purging error code
     */
    private function resolveFolder(KnowledgeFolder $f): Folder {
        // isCourseLead, not canManageCourse: the latter turns a database error into "not a lead",
        // which would purge the chunks during an outage.
        if (!$this->courses->isCourseLead($f->getCourseId(), $f->getOwnerUid())) {
            throw new KnowledgeFolderException('owner_not_lead');
        }
        if (!$this->users->userExists($f->getOwnerUid())) {
            throw new KnowledgeFolderException('owner_missing');
        }
        $userFolder = $this->rootFolder->getUserFolder($f->getOwnerUid());
        $node = $userFolder->getFirstNodeById($f->getFileId());
        if (!$node instanceof Folder || !$node->isReadable() || $node->getPath() === $userFolder->getPath()) {
            throw new KnowledgeFolderException('access_lost');
        }
        $this->assertNotWritableByOthers($node, $userFolder, $f->getOwnerUid(), $f->getCourseId());
        return $node;
    }

    /**
     * The tutor treats the folder's files as lead-written course material (approved, no moderation,
     * sent to the model like the material folder). So only text that nobody except course leads can
     * change may be indexed. Refused: a folder that the assigning lead does not own (incoming share:
     * its owner can always write, and the owner's own shares and parents are not walked here), a
     * group folder, external storage or incoming-share mount (detected by mount, the writers cannot be
     * listed), and a folder with a writable share on it, on a parent or on anything directly inside it
     * (user, group, link, mail, circle, room). Shares to co-leads may write. Looked up on every run,
     * so a share added later purges the chunks.
     *
     * @throws KnowledgeFolderException writable_by_others
     */
    private function assertNotWritableByOthers(Folder $node, Folder $userFolder, string $ownerUid, int $courseId): void {
        if (!$this->isLeadOwned($node, $ownerUid)) {
            throw new KnowledgeFolderException('writable_by_others');
        }
        $home = rtrim($userFolder->getPath(), '/') . '/';
        $types = [IShare::TYPE_USER, IShare::TYPE_GROUP, IShare::TYPE_LINK, IShare::TYPE_EMAIL,
            IShare::TYPE_REMOTE, IShare::TYPE_CIRCLE, IShare::TYPE_ROOM];
        // The folder is owned by the assigning lead (checked above), so its shares are the lead's.
        $sharers = [$ownerUid];
        $level = $node;
        for ($depth = 0; $depth < self::MAX_PARENT_DEPTH; $depth++) {
            foreach ($sharers as $sharer) {
                foreach ($types as $type) {
                    foreach ($this->shares->getSharesBy($sharer, $type, $level, true, 200, 0) as $share) {
                        $this->assertShareIsHarmless($share, $type, $courseId);
                    }
                }
            }
            $parent = $level->getParent();
            if (!$parent instanceof Folder) {
                break;
            }
            $parentPath = rtrim($parent->getPath(), '/') . '/';
            if ($parentPath === $home || !str_starts_with($parentPath, $home)) {
                break; // at or above the home folder
            }
            $level = $parent;
        }

        // What is indexed are the files inside: a writable share on one of them lets its
        // recipient change the text just the same.
        foreach ($sharers as $sharer) {
            foreach ($this->shares->getSharesInFolder($sharer, $node, true) as $shares) {
                foreach ($shares as $share) {
                    $this->assertShareIsHarmless($share, $share->getShareType(), $courseId);
                }
            }
        }
    }

    /** A share with write rights is fine only for a user who leads the course. */
    private function assertShareIsHarmless(IShare $share, int $type, int $courseId): void {
        if (((int)$share->getPermissions() & self::WRITE_PERMISSIONS) === 0) {
            return;
        }
        if ($type === IShare::TYPE_USER && $this->courses->isCourseLead($courseId, (string)$share->getSharedWith())) {
            return;
        }
        throw new KnowledgeFolderException('writable_by_others');
    }

    /**
     * Owned by the assigning lead (not by a co-lead: a co-lead's own shares and parents live in a tree
     * that is not walked here) and not on a group folder, external storage or incoming-share mount.
     */
    private function isLeadOwned(Node $node, string $ownerUid): bool {
        $owner = $node->getOwner();
        if ($owner === null || $owner->getUID() !== $ownerUid) {
            return false;
        }
        $mount = $node->getMountPoint();
        return !$mount instanceof IShareOwnerlessMount && !in_array($mount->getMountType(), self::FOREIGN_MOUNT_TYPES, true);
    }

    /**
     * The guards alone, no listing and no extraction. A failed guard purges the chunks (fail
     * closed); a folder that failed earlier and passes again is queued for a rebuild. Anything
     * else (storage down) leaves everything as it is.
     */
    public function accessCheck(KnowledgeFolder $f): void {
        $now = $this->time->getTime();
        try {
            $this->resolveFolder($f);
        } catch (KnowledgeFolderException $e) {
            $this->purge($f, $e->errorCode, $now);
            return;
        } catch (\Throwable $e) {
            $this->logger->warning('KnowledgeFolder {id}: access check failed: {error}', [
                'id' => $f->getId(), 'error' => $e->getMessage(), 'app' => 'learning',
            ]);
            return;
        }
        $f->setLastCheckedAt($now);
        if ($f->getStatus() === self::STATUS_ERROR) {
            // Access is back (or the last run failed): rebuild.
            $f->setStatus(self::STATUS_QUEUED);
            $f->setRequestedAt($now);
            $f->setFingerprint(null);
        }
        $f->setUpdatedAt($now);
        $this->folders->update($f);
    }

    /** Index run for one folder. The caller has claimed it (status indexing). */
    public function index(KnowledgeFolder $f, bool $force): void {
        $now = $this->time->getTime();
        try {
            $node = $this->resolveFolder($f);
        } catch (KnowledgeFolderException $e) {
            $this->purge($f, $e->errorCode, $now);
            return;
        } catch (\Throwable $e) {
            $this->fail($f, $now, $e);
            return;
        }

        try {
            $this->run($f, $node, $force, $now);
        } catch (\Throwable $e) {
            $this->fail($f, $now, $e);
        }
    }

    private function run(KnowledgeFolder $f, Folder $node, bool $force, int $now): void {
        $notice = null;
        $skipped = 0;
        /** @var list<File> $files */
        $files = [];
        foreach ($node->getDirectoryListing() as $child) {
            if (!$child instanceof File) {
                continue; // direct children only, no recursion (same rule as the material folder)
            }
            if (DocumentService::fileTypeForName($child->getName()) === null
                || $child->getSize() > self::MAX_FILE_BYTES
                || !DocumentService::mayBeDownloaded($child)) {
                $skipped++;
                continue;
            }
            // Counted in skipped_count: a file somebody else owns (a learner's or co-lead's share moved
            // in here) or one on a shared/group/external mount can be rewritten by a non-lead.
            if (!$this->isLeadOwned($child, $f->getOwnerUid())) {
                $skipped++;
                continue;
            }
            $files[] = $child;
        }
        usort($files, static fn(File $a, File $b): int => strcmp($a->getName(), $b->getName()));
        if (count($files) > self::MAX_FILES_PER_FOLDER) {
            $files = array_slice($files, 0, self::MAX_FILES_PER_FOLDER);
            $notice = 'truncated';
        }

        $parts = [];
        foreach ($files as $file) {
            $parts[] = $file->getId() . ':' . DocumentService::fileVersion($file) . ':' . $file->getName();
        }
        $fingerprint = hash('sha256', implode("\n", $parts));

        $f->setFolderName(mb_substr($node->getName(), 0, 255));
        // The fingerprint does not know about pdftotext: PDFs skipped for want of it are retried
        // as soon as it is installed, without waiting for a content change or a click.
        $pdfRetry = $f->getErrorCode() === 'pdf_unavailable' && $this->documents->isPdfTextExtractionAvailable();
        if (!$force && !$pdfRetry && $f->getFingerprint() === $fingerprint) {
            // Nothing changed: the content is as current as a rebuild would make it. Counting this
            // as the last index run keeps the age-based re-index from picking the folder every cycle.
            $f->setStatus(self::STATUS_OK);
            $f->setLastCheckedAt($now);
            $f->setLastIndexedAt($now);
            $f->setClaimedAt(null);
            $f->setUpdatedAt($now);
            $this->folders->update($f);
            return;
        }

        // Extract and chunk outside any transaction.
        /** @var list<array{file: string, chapter: ?string, text: string, tokens: int}> $rows */
        $rows = [];
        $indexedFiles = 0;
        foreach ($files as $file) {
            $type = (string)DocumentService::fileTypeForName($file->getName());
            if ($type === 'pdf' && !$this->documents->isPdfTextExtractionAvailable()) {
                $notice = $notice ?? 'pdf_unavailable';
                $skipped++;
                continue;
            }
            try {
                $text = $this->documents->extractTextFromContent($type, (string)$file->getContent());
            } catch (\Throwable) {
                $skipped++;
                continue;
            }
            $indexedFiles++;
            $name = $this->cleanName($file->getName());
            foreach ($this->chunker->splitText($text) as $piece) {
                if (count($rows) >= self::MAX_CHUNKS_PER_FOLDER) {
                    $notice = 'truncated';
                    break 2;
                }
                $rows[] = ['file' => $name, 'chapter' => $piece['chapter'] === null ? null : mb_substr($piece['chapter'], 0, 500),
                    'text' => $piece['text'], 'tokens' => $piece['tokens']];
            }
        }
        if ($rows === []) {
            $notice = $notice ?? 'no_text';
        }

        // Swap in one transaction.
        $this->db->beginTransaction();
        try {
            try {
                $fresh = $this->folders->findById((int)$f->getId());
            } catch (DoesNotExistException) {
                // Removed while the run was going: insert nothing.
                $this->db->rollBack();
                return;
            }
            if ($fresh->getStatus() === self::STATUS_ERROR) {
                // A purge (lost access) from another worker landed while this run was extracting:
                // do not bring the content back.
                $this->db->rollBack();
                return;
            }
            $this->chunks->deleteByKnowledgeFolder((int)$fresh->getId(), $fresh->getCourseId());
            foreach ($rows as $index => $row) {
                $chunk = new RagChunk();
                $chunk->setDocumentId(RagImportService::KNOWLEDGE_FOLDER_DOCUMENT_ID);
                $chunk->setCourseId($fresh->getCourseId());
                $chunk->setChapter($row['chapter']);
                $chunk->setText($row['text']);
                $chunk->setSourceFile($row['file']);
                $chunk->setChunkIndex($index);
                $chunk->setTokenCount($row['tokens']);
                $chunk->setCreatedAt($now);
                // No user_id: the chunks must not count as the lead's contributions.
                $chunk->setUserId(null);
                $chunk->setStatus('approved');
                $chunk->setSourceType(RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER);
                $chunk->setKnowledgeFolderId((int)$fresh->getId());
                $this->chunks->insert($chunk);
            }
            $fresh->setFolderName($f->getFolderName());
            $fresh->setStatus(self::STATUS_OK);
            $fresh->setErrorCode($notice);
            $fresh->setChunkCount(count($rows));
            $fresh->setFileCount($indexedFiles);
            $fresh->setSkippedCount($skipped);
            $fresh->setFingerprint($fingerprint);
            $fresh->setLastIndexedAt($now);
            $fresh->setLastCheckedAt($now);
            $fresh->setClaimedAt(null);
            $fresh->setUpdatedAt($now);
            $this->folders->update($fresh);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Fail closed: the chunks go with the access that justified them; a later good run restores them. */
    private function purge(KnowledgeFolder $f, string $errorCode, int $now): void {
        $this->db->beginTransaction();
        try {
            $this->chunks->deleteByKnowledgeFolder((int)$f->getId(), $f->getCourseId());
            $f->setStatus(self::STATUS_ERROR);
            $f->setErrorCode($errorCode);
            $f->setChunkCount(0);
            $f->setFileCount(0);
            $f->setSkippedCount(0);
            $f->setFingerprint(null);
            $f->setLastCheckedAt($now);
            $f->setClaimedAt(null);
            $f->setUpdatedAt($now);
            $this->folders->update($f);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Any other failure: the chunks stay, the next cycle retries. */
    private function fail(KnowledgeFolder $f, int $now, \Throwable $e): void {
        $this->logger->warning('KnowledgeFolder {id}: indexing failed: {error}', [
            'id' => $f->getId(), 'error' => $e->getMessage(), 'app' => 'learning',
        ]);
        try {
            $f->setStatus(self::STATUS_ERROR);
            $f->setErrorCode('index_failed');
            $f->setLastCheckedAt($now);
            $f->setClaimedAt(null);
            $f->setUpdatedAt($now);
            $this->folders->update($f);
        } catch (\Throwable) {
            // Best-effort status update; a stale claim is reclaimed after an hour.
        }
    }

    /** A file name as source label: control and format characters out, 255 characters at most. */
    private function cleanName(string $name): string {
        $clean = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $name) ?? '';
        $clean = mb_substr($clean, 0, 255);
        return $clean === '' ? 'file' : $clean;
    }
}
