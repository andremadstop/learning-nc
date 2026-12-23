<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\Activity\ActivityPublisher;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

class ReminderService {
    private const APP_ID = 'learning';
    private const USER_NOTIFICATIONS_ENABLED_KEY = 'notifications_enabled';
    private const LAST_DUE_REMINDER_KEY = 'last_due_reminder';
    private const LAST_STREAK_WARNING_KEY = 'last_streak_warning';
    private const EXAM_REMINDER_KEY_PREFIX = 'last_exam_reminder_';
    private const EXAM_REMINDER_DAYS = [7, 3, 1];

    private IDBConnection $db;
    private INotificationManager $notificationManager;
    private IConfig $config;
    private StreakService $streakService;
    private LoggerInterface $logger;
    private LeitnerService $leitnerService;
    private ActivityPublisher $activityPublisher;
    private ?IUserManager $userManager;

    public function __construct(
        IDBConnection $db,
        INotificationManager $notificationManager,
        IConfig $config,
        StreakService $streakService,
        LoggerInterface $logger,
        LeitnerService $leitnerService,
        ActivityPublisher $activityPublisher,
        ?IUserManager $userManager = null
    ) {
        $this->db = $db;
        $this->notificationManager = $notificationManager;
        $this->config = $config;
        $this->streakService = $streakService;
        $this->logger = $logger;
        $this->leitnerService = $leitnerService;
        $this->activityPublisher = $activityPublisher;
        $this->userManager = $userManager;
    }

    public function sendDueCardReminders(): int {
        $today = $this->today();
        $sent = 0;

        $disabled = $this->disabledAccounts();
        foreach ($this->getDueCountsByUser() as $userId => $dueByPool) {
            $userId = (string)$userId; // an account name of digits only comes back as an int key
            if (isset($disabled[$userId])) {
                continue;
            }
            try {
                if (!$this->notificationsEnabled($userId)) {
                    continue;
                }

                if ($this->config->getUserValue($userId, self::APP_ID, self::LAST_DUE_REMINDER_KEY, '') === $today) {
                    continue;
                }

                // GitHub #39: cards of pools the course switches closed for Leitner are not due
                // for the user; the Smart Queue leaves out the same pools.
                foreach ($this->leitnerService->getLeitnerClosedPoolIds($userId) as $closedPoolId) {
                    unset($dueByPool[$closedPoolId]);
                }
                $dueCount = array_sum($dueByPool);
                if ($dueCount <= 0) {
                    continue;
                }

                $created = $this->sendNotification($userId, 'due_reminder', 'due', $today, [
                    'due_count' => $dueCount,
                ]);
                $this->config->setUserValue($userId, self::APP_ID, self::LAST_DUE_REMINDER_KEY, $today);
                if ($created) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('ReminderService: failed to send due reminder for {user}: {error}', [
                    'user' => $userId,
                    'error' => $e->getMessage(),
                    'app' => self::APP_ID,
                ]);
            }
        }

        return $sent;
    }

    public function sendStreakWarnings(): int {
        $today = $this->today();
        $sent = 0;

        $disabled = $this->disabledAccounts();
        foreach ($this->getStreakCandidateUserIds() as $userId) {
            if (isset($disabled[$userId])) {
                continue;
            }
            try {
                if (!$this->notificationsEnabled($userId)) {
                    continue;
                }

                if ($this->config->getUserValue($userId, self::APP_ID, self::LAST_STREAK_WARNING_KEY, '') === $today) {
                    continue;
                }

                $streak = $this->streakService->getStreak($userId);
                if (($streak['current_streak'] ?? 0) <= 0 || ($streak['is_active_today'] ?? false)) {
                    continue;
                }

                if (($streak['last_activity_date'] ?? null) === null) {
                    continue;
                }

                $created = $this->sendNotification($userId, 'streak_warning', 'streak', $today, [
                    'streak_days' => (int)$streak['current_streak'],
                ]);
                $this->config->setUserValue($userId, self::APP_ID, self::LAST_STREAK_WARNING_KEY, $today);
                if ($created) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('ReminderService: failed to send streak warning for {user}: {error}', [
                    'user' => $userId,
                    'error' => $e->getMessage(),
                    'app' => self::APP_ID,
                ]);
            }
        }

        return $sent;
    }

    /**
     * Mandatory compliance reminder. Locked decision 2: does NOT gate on notificationsEnabled().
     * Delivers even when the user's voluntary notification opt-out is set.
     * Does NOT call getEMailAddress() — email-null safe by construction.
     * A disabled account is refused by the caller (CertificateReportService::remindMember).
     */
    public function sendComplianceReminder(string $targetUserId, int $courseId, array $params): bool {
        $created = $this->sendNotification($targetUserId, 'compliance_reminder', 'compliance', (string)$courseId, $params);
        // GitHub #85: also as an activity (email on by default), for EVERY reminder the lead sends —
        // also while the first one is still unread in the bell, which is exactly the case of
        // someone who never opens the web interface. The activity app batches the emails into its
        // digest; the route is rate-limited. Course id and title only — never $params, which name
        // the lead who sent it.
        $this->activityPublisher->toUser(ActivityPublisher::SUBJECT_COMPLIANCE_REMINDER, $targetUserId, $courseId);
        return $created;
    }

    public function sendExamReminders(): int {
        $sent = 0;
        $today = new \DateTimeImmutable('today');
        $targets = $this->getExamReminderTargets($today);

        $disabled = $this->disabledAccounts();
        foreach ($targets as $target) {
            $userId = (string)$target['user_id'];
            if (isset($disabled[$userId])) {
                continue;
            }
            $courseId = (int)$target['course_id'];
            $courseTitle = (string)$target['course_title'];
            $examDate = (string)$target['exam_date'];
            $daysUntilExam = (int)$target['days_until_exam'];

            try {
                if (!$this->notificationsEnabled($userId)) {
                    continue;
                }

                $configKey = self::EXAM_REMINDER_KEY_PREFIX . $courseId;
                $marker = $examDate . ':' . $daysUntilExam;
                if ($this->config->getUserValue($userId, self::APP_ID, $configKey, '') === $marker) {
                    continue;
                }

                $objectId = $courseId . '-' . str_replace('-', '', $examDate) . '-' . $daysUntilExam;
                $created = $this->sendNotification($userId, 'exam_reminder', 'exam', $objectId, [
                    'days' => $daysUntilExam,
                    'course_title' => $courseTitle,
                ]);
                $this->config->setUserValue($userId, self::APP_ID, $configKey, $marker);
                if ($created) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('ReminderService: failed to send exam reminder for {user} course {course}: {error}', [
                    'user' => $userId,
                    'course' => $courseId,
                    'error' => $e->getMessage(),
                    'app' => self::APP_ID,
                ]);
            }
        }

        return $sent;
    }

    /**
     * Nobody can read a reminder to a disabled account. Skipped before the "already sent" marker is
     * written, so the reminders start again once the account is enabled.
     *
     * @return array<array-key, true> keyed by user id
     */
    private function disabledAccounts(): array {
        return $this->userManager === null ? [] : DisabledAccounts::all($this->userManager);
    }

    private function notificationsEnabled(string $userId): bool {
        return $this->config->getUserValue(
            $userId,
            self::APP_ID,
            self::USER_NOTIFICATIONS_ENABLED_KEY,
            'yes'
        ) === 'yes';
    }

    /**
     * Due Leitner cards per user and pool.
     *
     * @return array<string, array<int, int>> user id => pool id => due cards
     */
    private function getDueCountsByUser(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'pool_id', $qb->createFunction('COUNT(*) as cnt'))
            ->from('learning_leitner_items')
            ->where($qb->expr()->lte('next_review', $qb->createNamedParameter(time())))
            ->groupBy('user_id', 'pool_id');

        $result = $qb->executeQuery();
        $counts = [];
        while ($row = $result->fetch()) {
            $counts[(string)$row['user_id']][(int)$row['pool_id']] = (int)$row['cnt'];
        }
        $result->closeCursor();

        return $counts;
    }

    private function getStreakCandidateUserIds(): array {
        $today = $this->today();
        $twoDaysAgo = (new \DateTimeImmutable('today'))->modify('-2 days')->format('Y-m-d');

        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('user_id')
            ->from('learning_user_stats')
            ->where($qb->expr()->gt('current_streak', $qb->createNamedParameter(0)))
            ->andWhere($qb->expr()->isNotNull('last_activity_date'))
            ->andWhere($qb->expr()->neq('last_activity_date', $qb->createNamedParameter($today)))
            ->andWhere($qb->expr()->gte('last_activity_date', $qb->createNamedParameter($twoDaysAgo)))
            ->orderBy('user_id', 'ASC');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        return array_map(static fn(array $row): string => (string)$row['user_id'], $rows);
    }

    private function getExamReminderTargets(\DateTimeImmutable $today): array {
        $examDates = [];
        foreach (self::EXAM_REMINDER_DAYS as $days) {
            $examDates[] = $today->modify('+' . $days . ' days')->format('Y-m-d');
        }

        $qb = $this->db->getQueryBuilder();
        // exam_date is 'YYYY-MM-DDTHH:MM' since the course tab uses <input type=datetime-local>,
        // legacy rows hold 'YYYY-MM-DD': match the date prefix, not the whole value.
        $dateMatches = array_map(
            fn (string $date) => $qb->expr()->like(
                'c.exam_date',
                $qb->createNamedParameter($this->db->escapeLikeParameter($date) . '%')
            ),
            $examDates
        );
        $qb->selectDistinct(['cm.user_id', 'c.id AS course_id', 'c.title AS course_title', 'c.exam_date'])
            ->from('learning_courses', 'c')
            ->innerJoin('c', 'learning_course_members', 'cm', $qb->expr()->eq('c.id', 'cm.course_id'))
            ->where($qb->expr()->eq('c.status', $qb->createNamedParameter('active')))
            ->andWhere($qb->expr()->eq('cm.role', $qb->createNamedParameter('student')))
            ->andWhere($qb->expr()->orX(...$dateMatches))
            ->orderBy('c.exam_date', 'ASC')
            ->addOrderBy('cm.user_id', 'ASC');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        $targets = [];
        foreach ($rows as $row) {
            // The date part only: the marker and the notification object id keep their date format.
            $examDate = substr((string)($row['exam_date'] ?? ''), 0, 10);
            $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $examDate);
            $errors = \DateTimeImmutable::getLastErrors();
            $hasWarnings = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
            if ($parsedDate === false || $hasWarnings || $parsedDate < $today) {
                continue;
            }

            $daysUntilExam = (int)$today->diff($parsedDate)->days;
            if (!in_array($daysUntilExam, self::EXAM_REMINDER_DAYS, true)) {
                continue;
            }

            $targets[] = [
                'user_id' => (string)$row['user_id'],
                'course_id' => (int)$row['course_id'],
                'course_title' => (string)$row['course_title'],
                'exam_date' => $examDate,
                'days_until_exam' => $daysUntilExam,
            ];
        }

        return $targets;
    }

    private function sendNotification(string $userId, string $subject, string $objectType, string $objectId, array $params): bool {
        $notification = $this->notificationManager->createNotification();
        $notification->setApp(self::APP_ID)
            ->setUser($userId)
            ->setObject($objectType, $objectId)
            ->setSubject($subject, $params);

        if ($this->notificationManager->getCount($notification) === 0) {
            $notification->setDateTime(new \DateTime());
            $this->notificationManager->notify($notification);
            return true;
        }

        return false;
    }

    private function today(): string {
        return (new \DateTimeImmutable('today'))->format('Y-m-d');
    }
}
