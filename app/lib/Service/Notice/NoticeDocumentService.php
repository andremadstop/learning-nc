<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Controller\CourseVideoController;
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
use OCA\Learning\Service\RequiredDocumentService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * The documents of a notice course. A notice has no material folder of the instructor's
 * choosing: the server keeps one per course in the owner's home, and the existing download,
 * open and confirm routes work on it (the download serves the evidence copy of the latest
 * version, DocumentController::download()).
 *
 * Every document is required (a learner confirms it after opening it) and every change of its
 * content is a numbered version (learning_notice_versions, insert only). Opens and confirmations
 * name the version number, and only one of the latest version counts
 * (RequiredDocumentService::evaluateNotice()), so a new version makes every earlier confirmation
 * stop counting, also when the new bytes equal an older version's or the storage keeps no
 * checksum. A change in Files reaches learners once the sync registered it as a version.
 *
 * Order of every write: check, write the file and the evidence copy (NoticeEvidenceStore), then
 * the rows in one transaction. The files layer writes its own rows over the same connection; an
 * error it caught inside our transaction would turn the COMMIT into a silent rollback on
 * PostgreSQL. When the rows fail, the file write is undone (a new file deleted, the previous
 * bytes put back from the evidence copy) and the caller gets the error, never a fake success.
 * Bytes nobody registered yet (an edit in Files) are never overwritten: they become a version first
 * and the upload is refused once, so the instructor knows.
 * Upload and new version run under the course's lock (NoticeLock), from the checks that depend on
 * the stored state to the commit.
 */
class NoticeDocumentService {
    public const BASE_FOLDER = 'Learning notices';
    /** File extensions a notice document may have (DocumentService::fileTypeFor() names their type). */
    public const EXTENSIONS = ['pdf', 'md'];
    public const DEFAULT_MAX_UPLOAD_MB = 50;
    public const MAX_TITLE_LENGTH = 255;
    public const MAX_NOTE_LENGTH = 2000;

    public const REASON_INITIAL = 'initial';
    public const REASON_NEW_FILE = 'new_file';
    public const REASON_DETECTED = 'detected';
    public const REASON_RECONFIRM = 'reconfirm';
    /** Who the audit chain names for a version found in Files (it has no publisher). */
    public const SYSTEM_ACTOR = 'system';

    public function __construct(
        private CourseMapper $courseMapper,
        private IRootFolder $rootFolder,
        private CourseService $courseService,
        private CourseDocumentMapper $documentMapper,
        private CourseVideoMapper $videoMapper,
        private NoticeVersionMapper $versionMapper,
        private RequiredDocumentService $requiredDocuments,
        private DocumentService $documentService,
        private NoticeEvidenceStore $evidence,
        private NoticeLock $lock,
        private AuditService $auditService,
        private IDBConnection $db,
        private ITimeFactory $timeFactory,
        private IAppConfig $appConfig,
        private IUserManager $userManager,
        private LoggerInterface $logger,
        private NoticeDueService $dues,
        private ?NoticeNotificationQueue $notifications = null,
    ) {
    }

    /**
     * The course's folder /Learning notices/<courseId> in the owner's home, created when missing,
     * and stored as the course's material folder (in DocumentService's spelling: leading slash,
     * no trailing slash). The owner-only setMaterialFolder() is bypassed on purpose: the server
     * chose the folder, not a user. Get-or-create, so it can be called again at any time.
     */
    public function ensureFolder(Course $course): Folder {
        $home = $this->rootFolder->getUserFolder((string)$course->getInstructorId());
        $base = $this->folderIn($home, self::BASE_FOLDER);
        $folder = $this->folderIn($base, (string)(int)$course->getId());

        $path = self::folderPath($course);
        if ($course->getMaterialFolder() !== $path) {
            $course->setMaterialFolder($path);
            $this->courseMapper->update($course);
        }
        return $folder;
    }

    public static function folderPath(Course $course): string {
        return '/' . self::BASE_FOLDER . '/' . (int)$course->getId();
    }

    private function folderIn(Folder $parent, string $name): Folder {
        try {
            $node = $parent->get($name);
        } catch (NotFoundException $e) {
            return $parent->newFolder($name);
        }
        if (!$node instanceof Folder) {
            throw new \RuntimeException('A file is in the way of the notice folder');
        }
        return $node;
    }

    /**
     * The notice course the actor manages (owner or co-instructor).
     *
     * @throws DoesNotExistException no such course
     * @throws \OCA\Learning\Service\ForbiddenException the actor does not teach it
     * @throws NoticeException 404 'not_a_notice' it is a normal course
     */
    public function managedNotice(int $courseId, string $actor): Course {
        $course = $this->courseService->assertInstructorOfCourse($courseId, $actor);
        if (!NoticePolicy::isNotice($course)) {
            throw new NoticeException('not_a_notice', 404);
        }
        return $course;
    }

    /**
     * A new document of the notice: stored in the course folder of the owner's home (also when a
     * co-instructor uploads it), required for every assignee, version 1.
     *
     * @return array<string, mixed> the document with its version (projectDocument())
     * @throws NoticeException invalid_name, invalid_type, invalid_pdf, empty_file, too_large (413),
     *         title_too_long, exists_use_new_version (409)
     */
    public function upload(int $courseId, string $actor, NoticeUpload $upload, ?string $title = null): array {
        $course = $this->managedNotice($courseId, $actor);
        $name = self::validName($upload->name);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new NoticeException('invalid_type');
        }
        $size = $this->checkContent($upload->tmpPath, $extension);
        $title = self::validTitle($title, $name);
        $sha = self::hashFile($upload->tmpPath);

        // The name check and the new file under the course's lock: two uploads of the same name
        // at once would otherwise both pass the check, and newFile() overwrites.
        return $this->lock->run($courseId, fn (): array => $this->uploadLocked($course, $actor, $upload, $name, $extension, $size, $title, $sha));
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadLocked(Course $course, string $actor, NoticeUpload $upload, string $name, string $extension, int $size, string $title, string $sha): array {
        $courseId = (int)$course->getId();
        $folder = $this->ensureFolder($course);
        $path = DocumentService::materialFilePath(DocumentService::normalizePath(self::folderPath($course)), $name);
        if ($folder->nodeExists($name) || $this->documentMapper->findByCourseAndPath($courseId, $path) !== null) {
            throw new NoticeException('exists_use_new_version', 409);
        }

        $this->storeEvidence($courseId, $sha, $upload->tmpPath, $size);
        try {
            $file = $this->createFile($folder, $name, $upload->tmpPath, $courseId);
        } catch (InvalidPathException $e) {
            throw new NoticeException('invalid_name');
        }

        $now = $this->timeFactory->getTime();
        try {
            $docVersion = DocumentService::fileVersion($file);
            $fileId = (int)$file->getId();
            $this->db->beginTransaction();
            $doc = new CourseDocument();
            $doc->setCourseId($courseId);
            $doc->setFilePath($path);
            $doc->setFileName($name);
            $doc->setFileType((string)DocumentService::fileTypeFor($extension));
            $doc->setStatus('uploaded');
            $doc->setFileSize($size);
            $doc->setFileId($fileId > 0 ? $fileId : null);
            $doc->setCreatedAt($now);
            $doc->setUpdatedAt($now);
            /** @var CourseDocument $doc */
            $doc = $this->documentMapper->insert($doc);
            $documentId = (int)$doc->getId();

            $content = $this->requiredDocuments->changeRequired($courseId, [$this->requiredRow($courseId, $documentId, $title)], [], $actor);
            $contentId = isset($content[0]) ? (int)$content[0]->getId() : null;

            $version = $this->insertVersion($courseId, $documentId, 1, self::REASON_INITIAL, $docVersion, $sha, $size, $name, null, $now, $actor);
            // a new document of a published notice: a round for everyone assigned now
            $rounds = $this->dues->createForVersion($courseId, $version, $now);
            $this->auditVersion($actor, $version, $contentId);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->deleteQuietly($file, $courseId, $sha);
            $this->logger->error('Notice upload failed and was undone: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
            throw $e;
        }
        $this->noteVersion($version, $rounds);
        return $this->projectDocument($doc, $version, $contentId);
    }

    /**
     * A new version of a document: new bytes (reason new_file) in place of the old ones (same
     * file, same id, same name; Files keeps the old bytes as a file version), or the same bytes
     * once more (reason reconfirm: nothing is written, everyone confirms again). Either way the
     * earlier confirmations of the document stop counting.
     *
     * A document whose file was deleted in Files gets it back with new_file. An upload equal to
     * the latest version is 'identical' only while the file still holds those bytes. After an edit
     * in Files nothing is uploaded at first: the edit is registered as a version (as the sync would)
     * and the call answers 'files_edit_registered' with its number; uploading again replaces it. An
     * upload equal to that edit is published at once. A file that cannot be read is replaced.
     * Reconfirm asks everyone to
     * confirm the latest version, so it is refused while the file holds other bytes.
     *
     * Everything from reading the latest version to the commit runs under the course's lock
     * (NoticeLock): two publishes at once would both write the file before either took a number,
     * and the loser's undo would put stale bytes over the winner's version.
     *
     * @return array<string, mixed> the document with its new version (projectDocument())
     * @throws NoticeException invalid_reason, note_too_long, no_file, type_mismatch, invalid_pdf,
     *         empty_file, too_large (413), identical (409), files_edit_registered (409),
     *         file_changed (409), file_missing (409),
     *         version_conflict (409), busy (409), not_found (404)
     */
    public function publishVersion(int $courseId, int $documentId, string $actor, ?NoticeUpload $upload, ?string $note, string $reason = self::REASON_NEW_FILE): array {
        $course = $this->managedNotice($courseId, $actor);
        if (!in_array($reason, [self::REASON_NEW_FILE, self::REASON_RECONFIRM], true)) {
            throw new NoticeException('invalid_reason');
        }
        $note = self::validNote($note);
        $doc = $this->documentOf($courseId, $documentId);

        $size = 0;
        $sha = '';
        if ($reason === self::REASON_NEW_FILE) {
            if ($upload === null) {
                throw new NoticeException('no_file');
            }
            $extension = strtolower(pathinfo((string)$doc->getFileName(), PATHINFO_EXTENSION));
            $uploadedExtension = strtolower(pathinfo($upload->name, PATHINFO_EXTENSION));
            if ($uploadedExtension !== $extension) {
                throw new NoticeException('type_mismatch');
            }
            $size = $this->checkContent($upload->tmpPath, $extension);
            $sha = self::hashFile($upload->tmpPath);
        }

        return $this->lock->run($courseId, fn (): array => $this->publishVersionLocked($course, $documentId, $actor, $upload, $note, $reason, $size, $sha));
    }

    /**
     * @return array<string, mixed>
     */
    private function publishVersionLocked(Course $course, int $documentId, string $actor, ?NoticeUpload $upload, ?string $note, string $reason, int $size, string $sha): array {
        $courseId = (int)$course->getId();
        // read again under the lock: the row as the last publish left it
        $doc = $this->documentOf($courseId, $documentId);
        $latest = $this->versionMapper->findLatest($courseId, $documentId);
        if ($latest === null) {
            throw new NoticeException('not_found', 404);
        }
        [$folder, $file] = $this->currentFile($course, $doc);
        $latestSha = (string)$latest->getContentSha256();

        $written = null; // 'replaced' | 'created': what to undo when the rows fail; 'kept': the file holds the bytes already
        $fileVersion = null;
        if ($reason === self::REASON_RECONFIRM) {
            if ($file === null) {
                throw new NoticeException('file_missing', 409);
            }
            [$sha, $size] = $this->hashNode($file);
            if (!hash_equals($latestSha, $sha)) {
                // The file was changed in Files since the latest version: confirming "again"
                // would register bytes nobody published. Upload the valid content instead.
                throw new NoticeException('file_changed', 409, ['version_no' => (int)$latest->getVersionNo()]);
            }
            $this->keepEvidence($file, $courseId, $sha, $size);
        } else {
            if ($upload === null) {
                throw new NoticeException('no_file');
            }
            $this->storeEvidence($courseId, $sha, $upload->tmpPath, $size);
            if ($file !== null) {
                // The bytes decide, not the file version (the same for an edit of the same size within
                // the same second on a storage without checksums).
                $fileVersion = DocumentService::fileVersion($file);
                try {
                    [$fileSha, $fileSize] = $this->hashNode($file);
                } catch (LockedException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    // The content is gone or cannot be decrypted: there is no edit to keep, and only
                    // a new version brings the document back.
                    $this->logger->warning('Notice {course}: the current file of document {document} cannot be read, the new version replaces it: {msg}', [
                        'app' => 'learning', 'course' => $courseId, 'document' => $documentId, 'msg' => $e->getMessage(),
                    ]);
                    [$fileSha, $fileSize] = [null, 0];
                }
                $edited = $fileSha !== null && !hash_equals($latestSha, $fileSha);
                if ($edited && !hash_equals($fileSha, $sha)) {
                    $edit = $this->registerDetected($courseId, $documentId, $latest, $file, $fileVersion, $fileSha, $fileSize);
                    throw new NoticeException('files_edit_registered', 409, ['version_no' => (int)$edit->getVersionNo()]);
                }
                if ($edited) {
                    $written = 'kept'; // the edit in Files is what is being uploaded: nothing to write
                } else {
                    if ($fileSha !== null) {
                        if (hash_equals($latestSha, $sha)) {
                            throw new NoticeException('identical', 409, ['version_no' => (int)$latest->getVersionNo()]);
                        }
                        $this->keepEvidence($file, $courseId, $fileSha, $fileSize); // what an undo puts back
                    }
                    $this->replaceContent($file, $upload->tmpPath, $courseId, $latest);
                    $written = 'replaced';
                }
            } else {
                $file = $this->createFile($folder, (string)$doc->getFileName(), $upload->tmpPath, $courseId);
                $written = 'created';
            }
        }

        $now = $this->timeFactory->getTime();
        try {
            // 'kept': the version from before the bytes were read, so that a later save still shows
            $docVersion = $written === 'kept' && $fileVersion !== null ? $fileVersion : DocumentService::fileVersion($file);
            $this->db->beginTransaction();
            if ($this->documentMapper->setConfirmAfter($courseId, $documentId, $now) === 0) {
                throw new NoticeException('not_found', 404);
            }
            if ($written !== null) {
                $fileId = (int)$file->getId();
                if ($written === 'created' && $fileId > 0) {
                    $doc->setFileId($fileId);
                }
                $doc->setFileSize($size);
                $doc->setUpdatedAt($now);
                $doc->setConfirmAfter($now);
                $this->documentMapper->update($doc);
            }
            $version = $this->insertVersion(
                $courseId, $documentId, (int)$latest->getVersionNo() + 1, $reason, $docVersion, $sha, $size,
                (string)$doc->getFileName(), $note, $now, $actor,
            );
            // a new round for everyone assigned now (the earlier confirmations no longer count)
            $rounds = $this->dues->createForVersion($courseId, $version, $now);
            $contentId = $this->contentIdOf($courseId, $documentId);
            $this->auditVersion($actor, $version, $contentId);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->undoWrite($written, $file, $courseId, $latest, $sha);
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                // Another publish of this document took the number first; the user retries.
                throw new NoticeException('version_conflict', 409);
            }
            if (!$e instanceof NoticeException) {
                $this->logger->error('Notice version failed and was undone: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
            }
            throw $e;
        }
        $this->noteVersion($version, $rounds);
        return $this->projectDocument($doc, $version, $contentId);
    }

    /**
     * Committed: the people with a round of the new version get a bell once the notice's lock is
     * released (NoticeLock, NoticeNotificationQueue). Nothing for a draft (no rounds).
     */
    private function noteVersion(NoticeVersion $version, int $rounds): void {
        if ($rounds > 0) {
            $this->notifications?->versionPublished((int)$version->getCourseId(), (int)$version->getDocumentId(), (int)$version->getVersionNo());
        }
    }

    /**
     * Changes made to the documents in Files (the sync job and "sync now"; the caller holds the
     * notice's lock, so this never takes it). A document whose file version matches no registered
     * version and whose bytes differ from the latest version gets an implicit version (reason
     * 'detected', no publisher): the bytes are kept as evidence, confirm_after moves to now, the
     * people assigned get a new round, audit notice.version.detected.
     *
     * Equal bytes under a new file version (a touch, or a storage that starts keeping checksums)
     * are no change: nobody has to confirm again, and the document remembers that file version
     * (notice_seen_version) so the file is not hashed again on every run. A missing or unreadable file is left alone
     * (the report marks it unavailable). Each document stands on its own: one that fails is
     * logged and the others are still checked.
     *
     * @return int versions registered
     */
    public function detectExternalChangesLocked(Course $course): int {
        $courseId = (int)$course->getId();
        $registered = 0;
        foreach ($this->dues->currentVersions($courseId) as $documentId => $latest) {
            try {
                if ($this->detectOne($course, (int)$documentId, $latest)) {
                    $registered++;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Notice {course}: a change of document {document} in Files could not be registered: {msg}', [
                    'app' => 'learning', 'course' => $courseId, 'document' => (int)$documentId, 'msg' => $e->getMessage(),
                ]);
            }
        }
        return $registered;
    }

    /** What notice_seen_version holds: the latest version's bytes and a file version verified to carry them. */
    public static function seenMarker(string $latestSha, string $docVersion): string {
        return hash('sha256', $latestSha . '|' . $docVersion);
    }

    private function detectOne(Course $course, int $documentId, NoticeVersion $latest): bool {
        $courseId = (int)$course->getId();
        try {
            [, $file] = $this->documentService->resolveMaterialFile($course, $documentId);
        } catch (\Throwable $e) {
            return false; // gone or not readable: shown as unavailable, a new version brings it back
        }
        $docVersion = DocumentService::fileVersion($file);
        // the marker names the latest version too: a newer version makes an old marker worthless
        $seenMarker = self::seenMarker((string)$latest->getContentSha256(), $docVersion);
        $seen = $this->documentMapper->noticeSeenVersion($courseId, $documentId);
        if ($seen !== null && hash_equals($seen, $seenMarker)) {
            return false; // seen before with the bytes of the latest version
        }
        // Only the latest version's file version means "unchanged". An older one again (a restore
        // in Files on a storage with checksums) is compared by its bytes below and becomes a new
        // version when they differ from the latest (Codex review: matching every version kept
        // the restore silent and counted a confirmation of the old bytes as one of the latest).
        if ($latest->getDocVersion() !== null && hash_equals((string)$latest->getDocVersion(), $docVersion)) {
            return false;
        }
        [$sha, $size] = $this->hashNode($file);
        if (hash_equals((string)$latest->getContentSha256(), $sha)) {
            // same bytes: no new version, nobody confirms again. The file version is remembered on
            // the document (the versions are insert only), so the next run does not read it again.
            $this->documentMapper->setNoticeSeenVersion($courseId, $documentId, $seenMarker);
            return false;
        }
        $this->registerDetected($courseId, $documentId, $latest, $file, $docVersion, $sha, $size);
        return true;
    }

    /**
     * Bytes found in Files that no version has: they become one (reason 'detected'), kept as
     * evidence, with new rounds and the audit event. The caller holds the lock and has hashed them.
     */
    private function registerDetected(int $courseId, int $documentId, NoticeVersion $latest, File $file, string $docVersion, string $sha, int $size): NoticeVersion {
        $this->keepEvidence($file, $courseId, $sha, $size);

        $now = $this->timeFactory->getTime();
        $doc = $this->documentOf($courseId, $documentId);
        try {
            $this->db->beginTransaction();
            if ($this->documentMapper->setConfirmAfter($courseId, $documentId, $now) === 0) {
                throw new NoticeException('not_found', 404);
            }
            $doc->setFileSize($size);
            $doc->setUpdatedAt($now);
            $doc->setConfirmAfter($now);
            $this->documentMapper->update($doc);
            $version = $this->insertVersion(
                $courseId, $documentId, (int)$latest->getVersionNo() + 1, self::REASON_DETECTED, $docVersion, $sha, $size,
                (string)$doc->getFileName(), null, $now, null,
            );
            $rounds = $this->dues->createForVersion($courseId, $version, $now);
            $context = [
                'course_id' => $courseId,
                'document_id' => $documentId,
                'version_no' => (int)$version->getVersionNo(),
                'reason' => self::REASON_DETECTED,
                'content_sha256' => $sha,
                'doc_version' => $docVersion,
            ];
            $contentId = $this->contentIdOf($courseId, $documentId);
            if ($contentId !== null) {
                $context['content_id'] = $contentId;
            }
            $this->auditService->logComplianceEvent(ComplianceEventTypes::NOTICE_VERSION_DETECTED, self::SYSTEM_ACTOR, $context);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        $this->noteVersion($version, $rounds);
        return $version;
    }

    /**
     * The version history of a document, newest first (instructors of the course).
     *
     * @return list<array<string, mixed>>
     */
    public function listVersions(int $courseId, int $documentId, string $actor): array {
        $this->managedNotice($courseId, $actor);
        $this->documentOf($courseId, $documentId);
        return array_map(fn (NoticeVersion $v): array => $this->projectVersion($v), $this->versionMapper->findByDocument($courseId, $documentId));
    }

    /**
     * One version as the instructors see it: who published it by display name (null = the change
     * was found in Files), never the account name.
     *
     * @return array<string, mixed>
     */
    public function projectVersion(NoticeVersion $version): array {
        $by = $version->getPublishedBy();
        $name = null;
        if ($by !== null && $by !== '') {
            $user = $this->userManager->get($by);
            $name = $user !== null ? $user->getDisplayName() : null;
        }
        return [
            'version_no' => (int)$version->getVersionNo(),
            'reason' => (string)$version->getReason(),
            'published_at' => (int)$version->getPublishedAt(),
            'published_by_name' => $name,
            'change_note' => $version->getChangeNote(),
            'content_sha256' => (string)$version->getContentSha256(),
            'file_size' => $version->getFileSize(),
            'file_name' => $version->getFileName(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function projectDocument(CourseDocument $doc, NoticeVersion $version, ?int $contentId): array {
        return [
            'document_id' => (int)$doc->getId(),
            'content_id' => $contentId,
            'file_name' => (string)$doc->getFileName(),
            'file_type' => (string)$doc->getFileType(),
            'file_size' => $doc->getFileSize(),
            'version' => $this->projectVersion($version),
        ];
    }

    /**
     * The document row of this notice, listed.
     *
     * @throws NoticeException 404 'not_found' another course's document (IDOR) or none
     */
    private function documentOf(int $courseId, int $documentId): CourseDocument {
        try {
            $doc = $this->documentMapper->findById($documentId);
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_found', 404);
        }
        if ((int)$doc->getCourseId() !== $courseId || $doc->getRemovedAt() !== null) {
            throw new NoticeException('not_found', 404);
        }
        return $doc;
    }

    /**
     * The course folder and the file of the document in it; the file is null when it was
     * deleted in Files (a new version brings it back). Anything else that keeps it from being
     * served (another row's file under this name, a share without download) is not_found.
     *
     * @return array{0: Folder, 1: ?File}
     */
    private function currentFile(Course $course, CourseDocument $doc): array {
        try {
            [, $file] = $this->documentService->resolveMaterialFile($course, (int)$doc->getId());
            $folder = $file->getParent();
            return [$folder, $file];
        } catch (NotFoundException $e) {
            $folder = $this->ensureFolder($course);
            if (DocumentService::isInMaterialFolder($doc, self::folderPath($course)) && !$folder->nodeExists((string)$doc->getFileName())) {
                return [$folder, null];
            }
            throw new NoticeException('not_found', 404);
        }
    }

    private function contentIdOf(int $courseId, int $documentId): ?int {
        $row = $this->videoMapper->findDocumentRowsByCourse($courseId)[$documentId] ?? null;
        return $row !== null ? (int)$row->getId() : null;
    }

    /** The required-content row of a new document, as CourseVideoController::setDocumentsRequired builds it. */
    private function requiredRow(int $courseId, int $documentId, string $title): CourseVideo {
        $maxSort = 0;
        foreach ($this->videoMapper->findByCourse($courseId) as $row) {
            $maxSort = max($maxSort, (int)$row->getSortOrder());
        }
        $video = new CourseVideo();
        $video->setCourseId($courseId);
        $video->setSourceType(CourseVideoController::DOCUMENT_SOURCE_TYPE);
        $video->setVideoRef((string)$documentId);
        $video->setDocumentId($documentId);
        $video->setTitle($title);
        $video->setDurationSeconds(null);
        $video->setSortOrder($maxSort + 1);
        $video->setCreatedAt($this->timeFactory->getTime());
        return $video;
    }

    private function insertVersion(
        int $courseId, int $documentId, int $versionNo, string $reason, string $docVersion, string $sha, int $size,
        string $fileName, ?string $note, int $now, ?string $actor,
    ): NoticeVersion {
        $version = new NoticeVersion();
        $version->setCourseId($courseId);
        $version->setDocumentId($documentId);
        $version->setVersionNo($versionNo);
        $version->setReason($reason);
        $version->setDocVersion($docVersion);
        $version->setContentSha256($sha);
        $version->setFileSize($size);
        $version->setFileName($fileName);
        $version->setBlobRef($sha);
        $version->setChangeNote($note);
        $version->setPublishedAt($now);
        $version->setPublishedBy($actor);
        /** @var NoticeVersion $inserted */
        $inserted = $this->versionMapper->insert($version);
        return $inserted;
    }

    private function auditVersion(string $actor, NoticeVersion $version, ?int $contentId): void {
        $context = [
            'course_id' => (int)$version->getCourseId(),
            'document_id' => (int)$version->getDocumentId(),
            'version_no' => (int)$version->getVersionNo(),
            'reason' => (string)$version->getReason(),
            'content_sha256' => (string)$version->getContentSha256(),
            'doc_version' => (string)$version->getDocVersion(),
        ];
        if ($contentId !== null) {
            $context['content_id'] = $contentId;
        }
        $this->auditService->logComplianceEvent(ComplianceEventTypes::NOTICE_VERSION_PUBLISHED, $actor, $context);
    }

    /**
     * A plain file name: no path, no dot segment, no hidden file, no control character.
     *
     * @throws NoticeException invalid_name
     */
    public static function validName(string $name): string {
        if ($name === '' || $name === '.' || $name === '..' || str_starts_with($name, '.')
            || strpbrk($name, "/\\\0") !== false || preg_match('/[\x00-\x1f\x7f]/', $name) === 1
            || strlen($name) > 255 || trim($name) !== $name || !mb_check_encoding($name, 'UTF-8')) {
            throw new NoticeException('invalid_name');
        }
        return $name;
    }

    /** @throws NoticeException title_too_long */
    private static function validTitle(?string $title, string $fileName): string {
        $title = trim((string)$title);
        if ($title === '') {
            return $fileName;
        }
        if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
            throw new NoticeException('title_too_long');
        }
        return $title;
    }

    /** @throws NoticeException note_too_long */
    private static function validNote(?string $note): ?string {
        $note = trim((string)$note);
        if ($note === '') {
            return null;
        }
        if (mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            throw new NoticeException('note_too_long');
        }
        return $note;
    }

    /**
     * Size and type of the uploaded bytes: not empty, not above notice_max_upload_mb, a PDF that
     * starts like one.
     *
     * @return int the size in bytes
     * @throws NoticeException empty_file, too_large (413), invalid_pdf
     */
    private function checkContent(string $tmpPath, string $extension): int {
        $size = is_file($tmpPath) ? filesize($tmpPath) : false;
        if ($size === false) {
            throw new NoticeException('no_file');
        }
        if ($size === 0) {
            throw new NoticeException('empty_file');
        }
        $maxMb = $this->maxUploadMb();
        if ($size > $maxMb * 1024 * 1024) {
            throw new NoticeException('too_large', 413, ['max_mb' => $maxMb]);
        }
        if ($extension === 'pdf') {
            $handle = fopen($tmpPath, 'rb');
            $head = is_resource($handle) ? fread($handle, 5) : false;
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($head !== '%PDF-') {
                throw new NoticeException('invalid_pdf');
            }
        }
        return (int)$size;
    }

    public function maxUploadMb(): int {
        try {
            $mb = $this->appConfig->getValueInt('learning', 'notice_max_upload_mb', self::DEFAULT_MAX_UPLOAD_MB);
        } catch (\Throwable $e) {
            // stored with another type (occ config:app:set --type=string): read it as text
            $mb = (int)$this->appConfig->getValueString('learning', 'notice_max_upload_mb', (string)self::DEFAULT_MAX_UPLOAD_MB);
        }
        return $mb > 0 ? $mb : self::DEFAULT_MAX_UPLOAD_MB;
    }

    /**
     * The largest file that can reach this server as a notice document: the notice limit, or
     * PHP's upload_max_filesize / post_max_size where they are lower (PHP drops a bigger request
     * before the app sees it). The manager view hands it to the upload form, which checks first.
     */
    public function uploadLimitMb(): int {
        $php = array_filter([self::iniBytes((string)ini_get('upload_max_filesize')), $this->postMaxBytes()], static fn (int $b): bool => $b > 0);
        return self::effectiveLimitMb($this->maxUploadMb(), $php === [] ? 0 : min($php));
    }

    /** @param int $phpBytes PHP's limit in bytes, 0 = none */
    public static function effectiveLimitMb(int $appMb, int $phpBytes): int {
        if ($phpBytes <= 0) {
            return $appMb;
        }
        return max(1, min($appMb, intdiv($phpBytes, 1024 * 1024)));
    }

    /** PHP's post_max_size in bytes, 0 = no limit. */
    public function postMaxBytes(): int {
        return self::iniBytes((string)ini_get('post_max_size'));
    }

    /** A php.ini size ("8M", "1G", "512K", "1048576") in bytes; 0 for none or nonsense. */
    public static function iniBytes(string $value): int {
        $value = trim($value);
        if (preg_match('/^(\d+)\s*([kmg]?)b?$/i', $value, $m) !== 1) {
            return 0;
        }
        $factor = match (strtolower($m[2])) {
            'k' => 1024,
            'm' => 1024 * 1024,
            'g' => 1024 * 1024 * 1024,
            default => 1,
        };
        return (int)$m[1] * $factor;
    }

    private static function hashFile(string $path): string {
        $sha = hash_file('sha256', $path);
        if ($sha === false) {
            throw new \RuntimeException('The uploaded file cannot be read');
        }
        return $sha;
    }

    /**
     * sha256 and size of a file's current bytes, read as a stream (no copy in memory).
     *
     * @return array{0: string, 1: int}
     */
    private function hashNode(File $file): array {
        $stream = $file->fopen('r');
        if (!is_resource($stream)) {
            throw new \RuntimeException('The notice document cannot be read');
        }
        $context = hash_init('sha256');
        $size = 0;
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                break;
            }
            $size += strlen($chunk);
            hash_update($context, $chunk);
        }
        fclose($stream);
        return [hash_final($context), $size];
    }

    /** @return resource */
    private static function openRead(string $path) {
        $handle = fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new \RuntimeException('The uploaded file cannot be read');
        }
        return $handle;
    }

    /** Keeps the file's current bytes (already hashed) as an evidence copy, unless there is one. */
    private function keepEvidence(File $file, int $courseId, string $sha, int $size): void {
        if ($this->evidence->has($courseId, $sha, $size)) {
            return;
        }
        $stream = $file->fopen('r');
        if (!is_resource($stream)) {
            throw new \RuntimeException('The notice document cannot be read');
        }
        try {
            $this->evidence->put($courseId, $sha, $stream, $size);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function storeEvidence(int $courseId, string $sha, string $tmpPath, int $size): void {
        $handle = self::openRead($tmpPath);
        try {
            $this->evidence->put($courseId, $sha, $handle, $size);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * Compensation of a failed upload: the file nobody's row points at goes again, unless somebody
     * saved other bytes into it since.
     *
     * @param string|null $writtenSha the bytes written; null = the write itself stopped half-way
     */
    private function deleteQuietly(File $file, int $courseId, ?string $writtenSha): void {
        try {
            if ($writtenSha !== null && !hash_equals($writtenSha, $this->hashNode($file)[0])) {
                $this->logger->warning('Notice {course}: a new file was saved in Files while its upload failed; that save is kept', [
                    'app' => 'learning', 'course' => $courseId,
                ]);
                return;
            }
            $file->delete();
        } catch (\Throwable $e) {
            $this->logger->error('Notice {course}: an uploaded file without its rows could not be removed: {msg}', [
                'app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The uploaded bytes as a new file; the caller has checked that there is none. A write that
     * stops half-way leaves no half file behind: it would block the name, or the sync would take it
     * for an edit. A locked name belongs to somebody else's write and is left alone.
     *
     * @throws InvalidPathException the name is not possible
     */
    private function createFile(Folder $folder, string $name, string $tmpPath, int $courseId): File {
        $source = self::openRead($tmpPath);
        try {
            $file = $folder->newFile($name, $source);
        } catch (\Throwable $e) {
            if ($e instanceof InvalidPathException || $e instanceof LockedException) {
                throw $e; // nothing of ours was written
            }
            try {
                $half = $folder->nodeExists($name) ? $folder->get($name) : null;
            } catch (\Throwable $lookup) {
                $half = null;
                $this->logger->error('Notice {course}: whether a failed upload left a file could not be read: {msg}', [
                    'app' => 'learning', 'course' => $courseId, 'msg' => $lookup->getMessage(),
                ]);
            }
            if ($half instanceof File) {
                $this->deleteQuietly($half, $courseId, null);
            }
            throw $e;
        }
        if (!$file instanceof File) {
            throw new \RuntimeException('The notice document is not a file');
        }
        return $file;
    }

    /**
     * Puts the uploaded bytes into the file. A write that stops half-way is undone; a file somebody
     * is saving right now (locked) was not written at all, and their save must not be overwritten.
     */
    private function replaceContent(File $file, string $tmpPath, int $courseId, NoticeVersion $latest): void {
        $source = self::openRead($tmpPath);
        try {
            $file->putContent($source);
        } catch (LockedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->undoWrite('replaced', $file, $courseId, $latest, null);
            throw $e;
        }
    }

    /**
     * Compensation of a failed version: a recreated file goes again; replaced bytes are put back
     * from the evidence copy of the version that is the latest NOW, read again after the
     * rollback. Under the course's lock that is the one read before the write; should another
     * version have been committed in between anyway (no file locking on this server), its bytes
     * are the ones the file must show, never the older ones. If the restore fails, the file shows
     * the new bytes without a version row: learners then see the document as updated since their
     * confirmation (the safe direction), and the log says so.
     *
     * A file that no longer holds the bytes written was saved in Files since: that save stays, and
     * the next sync registers it.
     *
     * @param string|null $writtenSha the bytes written; null = the write itself stopped half-way
     */
    private function undoWrite(?string $written, File $file, int $courseId, NoticeVersion $latest, ?string $writtenSha): void {
        if ($written === 'created') {
            $this->deleteQuietly($file, $courseId, $writtenSha);
            return;
        }
        if ($written !== 'replaced') {
            return;
        }
        $current = $latest;
        try {
            $current = $this->versionMapper->findLatest($courseId, (int)$latest->getDocumentId()) ?? $latest;
        } catch (\Throwable $e) {
            // the database is the reason we are here: restore what was the latest under the lock
        }
        try {
            if ($writtenSha !== null && !hash_equals($writtenSha, $this->hashNode($file)[0])) {
                $this->logger->warning('Notice {course}: document {document} was saved in Files while a version failed; that save is kept', [
                    'app' => 'learning', 'course' => $courseId, 'document' => (int)$latest->getDocumentId(),
                ]);
                return;
            }
            $file->putContent($this->evidence->read($courseId, (string)($current->getBlobRef() ?? $current->getContentSha256())));
        } catch (\Throwable $e) {
            $this->logger->error('Notice {course}: the previous bytes of document {document} could not be restored: {msg}', [
                'app' => 'learning', 'course' => $courseId, 'document' => (int)$latest->getDocumentId(), 'msg' => $e->getMessage(),
            ]);
        }
    }
}
