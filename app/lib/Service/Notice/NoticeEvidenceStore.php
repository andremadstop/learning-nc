<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Write-once copies of every published notice document version, as evidence of what people were
 * asked to confirm. The served file lives in the owner's home and can be edited or deleted in
 * Files, and its file versions expire; this copy cannot be reached by any user:
 *
 *   appdata_<instance>/learning/notices-<courseId>/<sha256 of the bytes>
 *
 * A version row names its copy in blob_ref (the sha256; the folder follows from the course id).
 * Versions with the same bytes share one copy, so a copy is never overwritten and never deleted
 * while a version row of the course names it. Copies of deleted notice courses, and copies no
 * version row names (a failed publish), are removed by sweepOrphans() in the daily
 * ConsistencyCheckJob, under the course's NoticeLock. No access checks here: NoticeDocumentService
 * does those.
 */
class NoticeEvidenceStore {
    public const FOLDER_PREFIX = 'notices-';
    private const SHA256 = '/^[0-9a-f]{64}$/D';

    public function __construct(
        private IAppData $appData,
        private IDBConnection $db,
        private LoggerInterface $logger,
        private NoticeLock $lock,
    ) {
    }

    /**
     * Stores the bytes of $source under their sha256, unless a complete copy is already there
     * (write-once). A copy of another size (left by an interrupted write) is replaced.
     *
     * The bytes are read once into a snapshot and checked against $sha256 and $size before
     * anything is written (Codex review): a caller that hashed a file and then opened it again
     * could otherwise store other bytes under the name of the first ones (a save in Files between
     * the two reads), and the download of a notice serves this copy as that version.
     *
     * @param resource $source read from its current position to the end
     * @throws \InvalidArgumentException $sha256 is no sha256 hex string
     * @throws \RuntimeException the bytes are not the ones named (nothing is written)
     */
    public function put(int $courseId, string $sha256, $source, int $size): void {
        self::assertSha($sha256);
        $folder = $this->folder($courseId, true);
        if ($folder === null) {
            throw new \RuntimeException('Cannot create the evidence folder of notice ' . $courseId);
        }
        if ($folder->fileExists($sha256) && $folder->getFile($sha256)->getSize() === $size) {
            return;
        }
        $snapshot = self::verifiedSnapshot($source, $sha256, $size);
        try {
            if ($folder->fileExists($sha256)) {
                $folder->getFile($sha256)->putContent($snapshot);
                return;
            }
            $folder->newFile($sha256, $snapshot);
        } finally {
            if (is_resource($snapshot)) {
                fclose($snapshot);
            }
        }
    }

    /**
     * A copy of $source (spilling to a temporary file past 2 MiB), rewound, once the bytes of the
     * copy itself are known to be $sha256 with $size bytes. The copy is hashed, not the source
     * (Codex review): a write that fails or stops short (temporary storage full) then shows as a
     * mismatch instead of a short copy under the right name.
     *
     * @param resource $source
     * @return resource
     * @throws \RuntimeException the copy failed, or its bytes are other ones
     */
    private static function verifiedSnapshot($source, string $sha256, int $size) {
        $snapshot = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($snapshot === false) {
            throw new \RuntimeException('Cannot open a snapshot for the evidence copy');
        }
        try {
            if (stream_copy_to_stream($source, $snapshot) === false || !rewind($snapshot)) {
                throw new \RuntimeException('The notice document could not be copied for its evidence copy');
            }
            $hash = hash_init('sha256');
            $read = hash_update_stream($hash, $snapshot);
            if ($read !== $size || !hash_equals($sha256, hash_final($hash))) {
                throw new \RuntimeException('The bytes read for the evidence copy are not the ones hashed (the file changed meanwhile)');
            }
            if (!rewind($snapshot)) {
                throw new \RuntimeException('The evidence snapshot cannot be rewound');
            }
        } catch (\Throwable $e) {
            fclose($snapshot);
            throw $e;
        }
        return $snapshot;
    }

    /** Whether a complete copy of these bytes is stored. Any error counts as "no". */
    public function has(int $courseId, string $sha256, int $size): bool {
        try {
            self::assertSha($sha256);
            $folder = $this->folder($courseId, false);
            return $folder !== null && $folder->fileExists($sha256) && $folder->getFile($sha256)->getSize() === $size;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The stored copy for reading.
     *
     * @return resource
     * @throws NotFoundException no copy of these bytes
     */
    public function read(int $courseId, string $sha256) {
        self::assertSha($sha256);
        $folder = $this->folder($courseId, false);
        if ($folder === null) {
            throw new NotFoundException('No evidence folder for notice ' . $courseId);
        }
        $stream = $folder->getFile($sha256)->read();
        if (!is_resource($stream)) {
            throw new NotFoundException('The evidence copy cannot be read');
        }
        return $stream;
    }

    /**
     * Removes the folders of notice courses that are gone and the copies no version row names,
     * once they are older than $minAgeSeconds, each course under its NoticeLock (a publish in
     * progress writes the copy before its row). A course whose lock is taken waits for the next
     * run. Best effort: a failure is logged per folder and the rest goes on.
     *
     * @return array{folders: int, files: int}
     */
    public function sweepOrphans(int $minAgeSeconds = 3600): array {
        $removed = ['folders' => 0, 'files' => 0];
        try {
            $folders = $this->appData->getDirectoryListing();
        } catch (\Throwable $e) {
            return $removed;
        }
        foreach ($folders as $folder) {
            $name = $folder->getName();
            if (!str_starts_with($name, self::FOLDER_PREFIX)) {
                continue;
            }
            $courseId = substr($name, strlen(self::FOLDER_PREFIX));
            if (!ctype_digit($courseId)) {
                continue;
            }
            try {
                // Under the course's lock, skipped while it is taken: an upload or a new version
                // writes its copy and commits the row naming it under that lock, so the copy of a
                // publish in progress is never taken for an orphan (also not a reused copy whose
                // mtime is old).
                $this->lock->tryRun((int)$courseId, function () use ($folder, $courseId, $minAgeSeconds, &$removed): void {
                    if (!$this->noticeExists((int)$courseId)) {
                        $folder->delete();
                        $removed['folders']++;
                        return;
                    }
                    $kept = array_fill_keys($this->blobRefs((int)$courseId), true);
                    foreach ($folder->getDirectoryListing() as $file) {
                        if (!isset($kept[$file->getName()]) && $file->getMTime() <= time() - $minAgeSeconds) {
                            $file->delete();
                            $removed['files']++;
                        }
                    }
                });
            } catch (\Throwable $e) {
                $this->logger->warning('Notice evidence: sweep of {folder} failed: {error}', [
                    'app' => 'learning', 'folder' => $name, 'error' => $e->getMessage(),
                ]);
            }
        }
        return $removed;
    }

    private static function assertSha(string $sha256): void {
        if (preg_match(self::SHA256, $sha256) !== 1) {
            throw new \InvalidArgumentException('Not a sha256 hex string');
        }
    }

    private function folder(int $courseId, bool $create): ?ISimpleFolder {
        $name = self::FOLDER_PREFIX . $courseId;
        try {
            return $this->appData->getFolder($name);
        } catch (NotFoundException $e) {
            return $create ? $this->appData->newFolder($name) : null;
        }
    }

    private function noticeExists(int $courseId): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
            ->from('learning_notices')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row !== false;
    }

    /** @return list<string> */
    private function blobRefs(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('blob_ref')
            ->from('learning_notice_versions')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNotNull('blob_ref'));
        $result = $qb->executeQuery();
        $refs = [];
        while (($row = $result->fetch()) !== false) {
            $refs[] = (string)$row['blob_ref'];
        }
        $result->closeCursor();
        return $refs;
    }
}
