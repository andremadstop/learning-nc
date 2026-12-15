<?php
declare(strict_types=1);

namespace OCA\Learning\BackgroundJob;

use OCA\Learning\Service\Notice\NoticeSyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Notices: every 15 minutes, the linked groups' members and the changes made to the documents in
 * Files (NoticeSyncService::runBatch(): at most 60 seconds per run, one notice at a time, a
 * cursor for the rest). Declared in info.xml (<background-jobs>).
 */
class NoticeSyncJob extends TimedJob {
    public const INTERVAL = 900;

    public function __construct(
        ITimeFactory $time,
        private readonly NoticeSyncService $sync,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(self::INTERVAL);
    }

    protected function run($argument): void {
        try {
            $stats = $this->sync->runBatch();
            if ($stats['failed'] > 0 || $stats['skipped'] > 0 || !$stats['done']) {
                $this->logger->info('NoticeSyncJob: {courses} synced, {skipped} busy, {failed} failed, {rest}', [
                    'app' => 'learning', 'courses' => $stats['courses'], 'skipped' => $stats['skipped'], 'failed' => $stats['failed'],
                    'rest' => $stats['done'] ? 'all reached' : 'the rest follows on the next run',
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('NoticeSyncJob: ' . $e->getMessage(), ['app' => 'learning']);
        }
    }
}
