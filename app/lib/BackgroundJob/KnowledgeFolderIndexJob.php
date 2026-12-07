<?php
declare(strict_types=1);
namespace OCA\Learning\BackgroundJob;

use OCA\Learning\Db\KnowledgeFolder;
use OCA\Learning\Db\KnowledgeFolderMapper;
use OCA\Learning\Db\RagChunkMapper;
use OCA\Learning\Service\KnowledgeFolderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Indexes the Nextcloud folders course leads assigned to the voice tutor, and re-checks that the
 * lead who assigned a folder still may read it. Every 5 minutes, same claim pattern as ChunkingJob.
 *
 * Per run, in order: orphan sweep, up to 2 queued folders (oldest request first), up to 20 access
 * checks (last check older than an hour), up to 2 age-based re-indexes (last index older than a
 * day). One folder failing never stops the others.
 */
class KnowledgeFolderIndexJob extends TimedJob {
    public const QUEUED_PER_RUN = 2;
    public const ACCESS_CHECKS_PER_RUN = 20;
    public const REINDEX_PER_RUN = 2;

    private ITimeFactory $timeFactory;

    public function __construct(
        ITimeFactory $time,
        private KnowledgeFolderMapper $folders,
        private RagChunkMapper $chunks,
        private KnowledgeFolderService $service,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->timeFactory = $time;
        $this->setInterval(5 * 60);
    }

    protected function run($argument): void {
        $now = $this->timeFactory->getTime();

        try {
            $swept = $this->chunks->deleteOrphanKnowledgeChunks($now - KnowledgeFolderService::STALE_CLAIM_SECONDS);
            if ($swept > 0) {
                $this->logger->info('KnowledgeFolderIndexJob: removed {count} orphan chunks', ['count' => $swept, 'app' => 'learning']);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('KnowledgeFolderIndexJob: orphan sweep failed: {error}', ['error' => $e->getMessage(), 'app' => 'learning']);
        }

        // Runs that died mid-way (claim older than an hour) are queued again by the claim below.
        $stale = $this->folders->findStaleClaims($now - KnowledgeFolderService::STALE_CLAIM_SECONDS, self::QUEUED_PER_RUN);
        $queued = $this->folders->findQueued(self::QUEUED_PER_RUN);
        $budget = self::QUEUED_PER_RUN;
        foreach (array_merge($queued, $stale) as $folder) {
            if ($budget <= 0) {
                break;
            }
            $wasStale = $folder->getStatus() === KnowledgeFolderService::STATUS_INDEXING;
            $claimed = $wasStale
                ? $this->folders->claim((int)$folder->getId(), KnowledgeFolderService::STATUS_INDEXING, $now, $now - KnowledgeFolderService::STALE_CLAIM_SECONDS)
                : $this->folders->claim((int)$folder->getId(), KnowledgeFolderService::STATUS_QUEUED, $now);
            if (!$claimed) {
                continue; // another worker has it
            }
            $budget--;
            $this->markClaimed($folder, $now);
            $this->guarded($folder, $now, fn() => $this->service->index($folder, $folder->getFingerprint() === null));
        }

        foreach ($this->folders->findDueForAccessCheck($now - KnowledgeFolderService::ACCESS_CHECK_SECONDS, self::ACCESS_CHECKS_PER_RUN) as $folder) {
            $this->guarded($folder, $now, fn() => $this->service->accessCheck($folder));
        }

        foreach ($this->folders->findDueForReindex($now - KnowledgeFolderService::REINDEX_SECONDS, self::REINDEX_PER_RUN) as $folder) {
            if (!$this->folders->claim((int)$folder->getId(), KnowledgeFolderService::STATUS_OK, $now)) {
                continue;
            }
            $this->markClaimed($folder, $now);
            $this->guarded($folder, $now, fn() => $this->service->index($folder, false));
        }
    }

    /**
     * claim() wrote status and claim time with one UPDATE; the entity learns it too, or setting
     * the status back to 'ok' later would look like no change and never be written.
     */
    private function markClaimed(KnowledgeFolder $folder, int $now): void {
        $folder->setStatus(KnowledgeFolderService::STATUS_INDEXING);
        $folder->setClaimedAt($now);
    }

    private function guarded(KnowledgeFolder $folder, int $now, callable $work): void {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->warning('KnowledgeFolderIndexJob: folder {id} failed: {error}', [
                'id' => $folder->getId(), 'error' => $e->getMessage(), 'app' => 'learning',
            ]);
            try {
                $folder->setStatus(KnowledgeFolderService::STATUS_ERROR);
                $folder->setErrorCode('index_failed');
                // Counts as a check: the retry comes with the hourly access check, not on the next run.
                $folder->setLastCheckedAt($now);
                $folder->setClaimedAt(null);
                $this->folders->update($folder);
            } catch (\Throwable) {
                // Best-effort status update, as in ChunkingJob.
            }
        }
    }
}
