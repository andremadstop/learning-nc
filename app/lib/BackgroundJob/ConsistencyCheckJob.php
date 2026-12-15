<?php
declare(strict_types=1);
namespace OCA\Learning\BackgroundJob;

use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\QuestionMediaStorage;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\XpService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

class ConsistencyCheckJob extends TimedJob {
    private IDBConnection $db;
    private XpService $xpService;
    private StreakService $streakService;
    private ICacheFactory $cacheFactory;
    private LoggerInterface $logger;

    private const BATCH_SIZE = 500;

    public function __construct(
        ITimeFactory $time,
        IDBConnection $db,
        XpService $xpService,
        StreakService $streakService,
        ICacheFactory $cacheFactory,
        LoggerInterface $logger,
        private ?QuestionMediaStorage $mediaStorage = null,
        private ?NoticeEvidenceStore $noticeEvidence = null,
    ) {
        parent::__construct($time);
        $this->setInterval(24 * 3600); // Once per day
        $this->db = $db;
        $this->xpService = $xpService;
        $this->streakService = $streakService;
        $this->cacheFactory = $cacheFactory;
        $this->logger = $logger;
    }

    protected function run($argument): void {
        // Process oldest-updated users first — bounded batch ensures scalability,
        // ORDER BY ensures all users are eventually reconciled (R2 #4)
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id')
           ->from('learning_user_stats')
           ->orderBy('updated_at', 'ASC')
           ->setMaxResults(self::BATCH_SIZE);
        $result = $qb->executeQuery();

        $cache = $this->cacheFactory->createDistributed('learning');
        $count = 0;

        while ($row = $result->fetch()) {
            $userId = $row['user_id'];
            try {
                $this->reconcileUser($userId, $cache);
                $count++;
            } catch (\Throwable $e) {
                $this->logger->warning('ConsistencyCheckJob: failed to reconcile user {userId}: {error}', [
                    'userId' => $userId,
                    'error' => $e->getMessage(),
                    'app' => 'learning',
                ]);
            }
        }
        $result->closeCursor();

        $this->logger->info('ConsistencyCheckJob: reconciled {count} users', [
            'count' => $count,
            'app' => 'learning',
        ]);

        // GitHub #66: media of questions and pools that are gone (a cascade, a failed delete).
        try {
            $this->mediaStorage?->sweepOrphans();
        } catch (\Throwable $e) {
            $this->logger->warning('ConsistencyCheckJob: question media sweep failed: {error}', [
                'error' => $e->getMessage(),
                'app' => 'learning',
            ]);
        }

        // Evidence copies of notice documents whose notice course is gone, or that no version
        // row names (a publish that failed after writing its copy).
        try {
            $this->noticeEvidence?->sweepOrphans();
        } catch (\Throwable $e) {
            $this->logger->warning('ConsistencyCheckJob: notice evidence sweep failed: {error}', [
                'error' => $e->getMessage(),
                'app' => 'learning',
            ]);
        }
    }

    private function reconcileUser(string $userId, $cache): void {
        // Recalculate sessions and mastered; XP and level only ever go up (XpService::updateUserStats)
        $this->xpService->updateUserStats($userId);

        // Recalculate streak from session history
        $streak = $this->streakService->getStreak($userId);
        // GitHub #36: the streak is empty with gamification off, the last activity is not; it
        // comes from the sessions either way (at-risk signals, "Last active", online dot).
        $lastActivity = $streak['last_activity_date'] ?? $this->streakService->lastActivityDate($userId);

        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_user_stats')
           ->set('current_streak', $qb->createNamedParameter($streak['current_streak']))
           ->set('longest_streak', $qb->createFunction(
               'CASE WHEN ' . $qb->createNamedParameter($streak['longest_streak']) .
               ' > longest_streak THEN ' . $qb->createNamedParameter($streak['longest_streak']) .
               ' ELSE longest_streak END'
           ))
           ->set('last_activity_date', $qb->createNamedParameter($lastActivity))
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $qb->executeStatement();

        $cache->remove('user_state_' . $userId);
    }
}
