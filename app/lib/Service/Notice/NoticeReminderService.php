<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeReminder;
use OCA\Learning\Db\NoticeReminderMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\CourseService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Reminders of notices: automatic ones before the due date and the instructors' "remind
 * everyone who has not confirmed".
 *
 * Automatic (sendDue(), from SendRemindersJob every hour): for each reminder day n of a notice
 * (default 3 and 0) the reminder of a round fires at 09:00 local time n days before its due day,
 * in the round's timezone snapshot, so the hour of the job does not matter. A threshold that lay
 * before the round started is skipped, not sent late; nothing fires a day after the due date.
 * Only the current round of an open assignment period counts (its version is the newest, its
 * period the person's current one), only while it is open or overdue, only for enabled accounts.
 *
 * Every slot of a round ('auto:3', 'auto:0', 'manual:<epoch>') is claimed once through
 * UNIQUE(due_id, slot) (NoticeReminderMapper); the claim becomes a proof once delivered_at is
 * set, a claim never delivered is taken over after an hour. Per person and notice one bell and
 * activity per run, whatever fired: after a cron outage every threshold that passed is claimed
 * but one reminder goes out. A new version or a re-join creates a new round, so the slots arm
 * again by themselves.
 *
 * The reminders go out through NoticeNotificationQueue::remind() after the claims are written,
 * per person, never under the notice's lock (none is taken: the claims are atomic on their own).
 * Like the compliance reminder, the voluntary opt-out of learning notifications does not apply.
 */
class NoticeReminderService {
    public const SLOT_AUTO = 'auto:';
    public const SLOT_MANUAL = 'manual:';
    /** A claim without delivery older than this is taken over. */
    public const STALE_SECONDS = 3600;
    public const DEFAULT_MANUAL_COOLDOWN_MINUTES = 60;
    public const MAX_MANUAL_COOLDOWN_MINUTES = 1440;
    private const DAY = 86400;

    public function __construct(
        private CourseService $courseService,
        private NoticeMapper $noticeMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private NoticeDueMapper $dueMapper,
        private NoticeReminderMapper $reminderMapper,
        private NoticeDueService $dues,
        private NoticeService $notices,
        private NoticeReportService $reports,
        private NoticeNotificationQueue $queue,
        private AuditService $auditService,
        private IUserManager $userManager,
        private IAppConfig $appConfig,
        private ITimeFactory $timeFactory,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The cooldown between two manual reminders of a notice: app value
     * notice_manual_remind_minutes (default 60, 0..1440), in seconds.
     */
    public static function cooldownSeconds(IAppConfig $appConfig): int {
        $minutes = $appConfig->getValueString('learning', 'notice_manual_remind_minutes', (string)self::DEFAULT_MANUAL_COOLDOWN_MINUTES);
        $minutes = ctype_digit(trim($minutes)) ? (int)trim($minutes) : self::DEFAULT_MANUAL_COOLDOWN_MINUTES;
        return min(self::MAX_MANUAL_COOLDOWN_MINUTES, $minutes) * 60;
    }

    /**
     * When the next manual reminder is possible: null = now. The cooldown claim needs
     * last_manual_remind_at < now - cooldown, so it is one second after the cooldown.
     */
    public static function nextPossibleAt(?int $lastManualRemindAt, int $cooldownSeconds, int $now): ?int {
        if ($lastManualRemindAt === null) {
            return null;
        }
        $next = $lastManualRemindAt + $cooldownSeconds + 1;
        return $next > $now ? $next : null;
    }

    /**
     * The automatic reminders that are due now. Never throws for one notice: a failing notice is
     * logged and the others go on.
     *
     * @return int people reminded
     */
    public function sendDue(?int $now = null): int {
        $now ??= $this->timeFactory->getTime();
        $byCourse = [];
        foreach ($this->dueMapper->findDueBetween($now - self::DAY, $now + (NoticeService::MAX_REMINDER_OFFSET + 1) * self::DAY) as $due) {
            $byCourse[(int)$due->getCourseId()][] = $due;
        }
        $sent = 0;
        foreach ($byCourse as $courseId => $rounds) {
            try {
                $sent += $this->sendDueForCourse((int)$courseId, $rounds, $now);
            } catch (\Throwable $e) {
                $this->logger->warning('Notice {course}: automatic reminders failed: {msg}', [
                    'app' => 'learning', 'course' => (int)$courseId, 'msg' => $e->getMessage(),
                ]);
            }
        }
        return $sent;
    }

    /**
     * @param list<NoticeDue> $rounds rounds of this notice due around now
     */
    private function sendDueForCourse(int $courseId, array $rounds, int $now): int {
        try {
            $notice = $this->noticeMapper->findByCourse($courseId);
        } catch (DoesNotExistException $e) {
            return 0;
        }
        if ($notice->getPublishedAt() === null) {
            return 0;
        }
        $offsets = $this->notices->effectiveReminderOffsets($notice);
        $active = $this->activeAssignments($courseId);
        $current = $this->dues->currentVersions($courseId);

        /** @var array<string, list<array{NoticeDue, string}>> $firing uid => [round, slot] */
        $firing = [];
        foreach ($rounds as $due) {
            $uid = (string)$due->getUserId();
            if (!self::isCurrentRound($due, $active[$uid] ?? null, $current) || $now >= (int)$due->getDueAt() + self::DAY) {
                continue;
            }
            foreach ($offsets as $daysBefore) {
                $fireAt = NoticeDeadline::reminderAt((int)$due->getDueAt(), $daysBefore, (string)$due->getTimezone());
                // a threshold before the round started is skipped, not sent at once
                if ($now >= $fireAt && $fireAt > (int)$due->getStartsAt()) {
                    $firing[$uid][] = [$due, self::SLOT_AUTO . $daysBefore];
                }
            }
        }
        if ($firing === []) {
            return 0;
        }

        $open = $this->reports->openDues($courseId, array_values(array_intersect_key($active, $firing)));
        $existing = [];
        $dueIds = [];
        foreach ($firing as $slots) {
            foreach ($slots as [$due]) {
                $dueIds[] = (int)$due->getId();
            }
        }
        foreach ($this->reminderMapper->findByDueIds($dueIds) as $row) {
            $existing[self::claimKey((int)$row->getDueId(), (string)$row->getSlot())] = $row;
        }

        $sent = 0;
        foreach ($firing as $uid => $slots) {
            $uid = (string)$uid;
            $mine = $open[$uid] ?? null;
            if ($mine === null || !$this->accountEnabled($uid)) {
                continue; // everything confirmed, or the account is disabled
            }
            $won = [];
            foreach ($slots as [$due, $slot]) {
                if (!in_array((int)$due->getDocumentId(), $mine['document_ids'], true)) {
                    continue; // this document is confirmed
                }
                if ($this->claim($due, $slot, $existing[self::claimKey((int)$due->getId(), $slot)] ?? null, $now)) {
                    $won[] = [(int)$due->getId(), $slot];
                }
            }
            if ($won === []) {
                continue;
            }
            // one reminder for whatever fired (also several thresholds after a cron outage)
            if ($this->queue->remind($courseId, $uid, $mine['due_at'])) {
                foreach ($won as [$dueId, $slot]) {
                    $this->reminderMapper->markDelivered($dueId, $slot, $now);
                }
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * "Remind everyone who has not confirmed": every person assigned now with a document open
     * or overdue, whose account is enabled (NoticeReportService::remindTargets(), the rule the
     * report's button counts with). At most once per cooldown (atomic; 429 with
     * next_possible_at), claimed only after everything is read; nobody to remind uses no
     * cooldown. A person whose reminder fails is counted as failed, the others go on. The text
     * of the notice is the explanation; the sender adds none. One audit event notice.reminded
     * {course_id, count} with the reminders that went out.
     *
     * @return array{sent: int, failed: int, skipped_confirmed: int, skipped_disabled: int, next_possible_at: int|null}
     * @throws NoticeException not_a_notice (404), archived (409), not_published (409), cooldown (429, with next_possible_at)
     */
    public function remindManually(int $courseId, string $actor): array {
        $course = $this->courseService->assertInstructorOfCourse($courseId, $actor);
        if (!NoticePolicy::isNotice($course)) {
            throw new NoticeException('not_a_notice', 404);
        }
        if ($course->getStatus() === 'archived') {
            throw new NoticeException('archived', 409);
        }
        try {
            $notice = $this->noticeMapper->findByCourse($courseId);
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_a_notice', 404);
        }
        if ($notice->getPublishedAt() === null) {
            throw new NoticeException('not_published', 409);
        }
        $now = $this->timeFactory->getTime();
        $cooldown = self::cooldownSeconds($this->appConfig);

        $active = $this->activeAssignments($courseId);
        // the same rule as the report's button count (NoticeReportService::remindTargets())
        $targets = $active !== [] ? $this->reports->remindTargets($courseId, array_values($active))
            : ['recipients' => [], 'skipped_confirmed' => 0, 'skipped_disabled' => 0];
        $recipients = $targets['recipients'];
        $result = ['sent' => 0, 'failed' => 0, 'skipped_confirmed' => $targets['skipped_confirmed'], 'skipped_disabled' => $targets['skipped_disabled']];
        if ($recipients === []) {
            return $result + ['next_possible_at' => self::nextPossibleAt($notice->getLastManualRemindAt(), $cooldown, $now)];
        }

        // everything that is read comes before the cooldown is claimed: a failing read must not
        // use up the cooldown without anybody reminded
        $current = $this->dues->currentVersions($courseId);
        /** @var array<string, list<NoticeDue>> $rounds */
        $rounds = [];
        foreach ($this->dueMapper->findByCourseAndUsers($courseId, array_map('strval', array_keys($recipients))) as $due) {
            $uid = (string)$due->getUserId();
            if (isset($recipients[$uid]) && self::isCurrentRound($due, $active[$uid] ?? null, $current)
                && in_array((int)$due->getDocumentId(), $recipients[$uid]['document_ids'], true)) {
                $rounds[$uid][] = $due;
            }
        }

        if ($this->noticeMapper->claimManualRemind($courseId, $now, $cooldown) !== 1) {
            $last = $this->noticeMapper->findByCourse($courseId)->getLastManualRemindAt();
            throw new NoticeException('cooldown', 429, [
                'next_possible_at' => self::nextPossibleAt($last, $cooldown, $now) ?? $now + 1,
            ]);
        }

        // from here on nothing throws: each person on their own, and the audit event always
        // carries the number of reminders that went out
        $slot = self::SLOT_MANUAL . $now;
        foreach ($recipients as $uid => $mine) {
            $uid = (string)$uid;
            try {
                $won = [];
                foreach ($rounds[$uid] ?? [] as $due) {
                    if ($this->reminderMapper->insertOnce((int)$due->getId(), $courseId, $uid, $slot, $now)) {
                        $won[] = (int)$due->getId();
                    }
                }
                $delivered = $this->queue->remind($courseId, $uid, $mine['due_at']);
            } catch (\Throwable $e) {
                $this->logger->warning('Notice {course}: a manual reminder could not be sent: {msg}', [
                    'app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage(),
                ]);
                $result['failed']++;
                continue;
            }
            if (!$delivered) {
                $result['failed']++;
                continue;
            }
            $result['sent']++; // the bell is out, whether or not its proof can be written
            try {
                foreach ($won as $dueId) {
                    $this->reminderMapper->markDelivered($dueId, $slot, $now);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Notice {course}: a reminder went out, its delivery could not be recorded: {msg}', [
                    'app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage(),
                ]);
            }
        }
        try {
            $this->auditService->logComplianceEvent(ComplianceEventTypes::NOTICE_REMINDED, $actor, [
                'course_id' => $courseId,
                'count' => $result['sent'],
            ]);
        } catch (\Throwable $e) {
            // the reminders went out; the instructor must see their numbers, not an error
            $this->logger->error('Notice {course}: the reminder could not be written to the audit chain: {msg}', [
                'app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage(),
            ]);
        }
        return $result + ['next_possible_at' => self::nextPossibleAt($now, $cooldown, $now)];
    }

    /**
     * Claims a slot: a new row, or the takeover of a claim that was never delivered and is older
     * than STALE_SECONDS. A delivered slot, or a fresh claim of another run, is not claimed.
     */
    private function claim(NoticeDue $due, string $slot, ?NoticeReminder $existing, int $now): bool {
        if ($existing === null) {
            return $this->reminderMapper->insertOnce((int)$due->getId(), (int)$due->getCourseId(), (string)$due->getUserId(), $slot, $now);
        }
        if ($existing->getDeliveredAt() !== null || (int)$existing->getSentAt() > $now - self::STALE_SECONDS) {
            return false;
        }
        return $this->reminderMapper->reclaimStale((int)$due->getId(), $slot, $now, $now - self::STALE_SECONDS);
    }

    /**
     * A round counts while it is the person's current one: their open period and the newest
     * version of its document.
     *
     * @param array<int, \OCA\Learning\Db\NoticeVersion> $current document id => current version
     */
    private static function isCurrentRound(NoticeDue $due, ?NoticeAssignment $assignment, array $current): bool {
        if ($assignment === null || $assignment->getLeftAt() !== null
            || (int)$due->getPeriodStart() !== (int)$assignment->getAssignedAt()) {
            return false;
        }
        $version = $current[(int)$due->getDocumentId()] ?? null;
        return $version !== null && (int)$version->getVersionNo() === (int)$due->getVersionNo();
    }

    /** @return array<string, NoticeAssignment> uid => open period */
    private function activeAssignments(int $courseId): array {
        $active = [];
        foreach ($this->assignmentMapper->findByCourse($courseId) as $row) {
            if ($row->getLeftAt() === null) {
                $active[(string)$row->getUserId()] = $row;
            }
        }
        return $active;
    }

    private function accountEnabled(string $uid): bool {
        $user = $this->userManager->get($uid);
        return $user !== null && $user->isEnabled();
    }

    private static function claimKey(int $dueId, string $slot): string {
        return $dueId . "\0" . $slot;
    }
}
