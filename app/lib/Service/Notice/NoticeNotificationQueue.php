<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Activity\ActivityPublisher;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager as INotificationManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The bells and activities of notices: "please read and confirm by …" when someone gets the
 * notice (publishing, assigning, joining a linked group) and when a document gets a new version.
 *
 * The services that change a notice only note what happened, right after their transaction
 * committed (assigned(), versionPublished()); NoticeLock sends it all once the notice's lock is
 * released (flush()). So nothing is sent from inside a transaction or while the notice is locked,
 * and what is sent is read back from the database first: a round that was rolled back, a period
 * that closed again in the same run or a notice that is no longer published sends nothing.
 *
 * Per person and notice one bell and one activity per flush, whatever happened in it: a person
 * who got the notice gets "assigned" (it covers every document), anyone else whose documents got
 * new versions gets one "new version" (naming the document when it is the only one open; a first
 * version, i.e. a new document, is announced like "assigned"). Each bell replaces the person's
 * earlier bells of the notice and names their earliest open due date, so only one is active. Who
 * has nothing open (back in a linked group with a valid confirmation) gets nothing.
 *
 * Bell and activity carry only ids and numbers (course_id, document_id, version_no, due_at):
 * Notifier and Activity\Provider read the title and the excerpt of the text when they render,
 * so an edited text shows its new wording and a person who left sees none of it.
 *
 * Best effort: a failing notification or activity backend is logged, per person, and never
 * fails the change that caused it (that has committed before).
 */
class NoticeNotificationQueue {
    /** Bell and activity share their subjects. */
    public const SUBJECT_ASSIGNED = ActivityPublisher::SUBJECT_NOTICE_ASSIGNED;
    public const SUBJECT_VERSION = ActivityPublisher::SUBJECT_NOTICE_VERSION;
    public const SUBJECT_REMINDER = ActivityPublisher::SUBJECT_NOTICE_REMINDER;
    /** The object of every notice bell: markProcessed() by it clears a person's bells of a notice. */
    public const OBJECT_TYPE = 'notice';

    /** @var array<int, array<string, true>> course id => uid => true */
    private array $assigned = [];
    /** @var array<int, array<int, int>> course id => document id => version no */
    private array $versions = [];

    public function __construct(
        private NoticeMapper $noticeMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private NoticeDueMapper $dueMapper,
        private NoticeDueService $dues,
        private INotificationManager $notificationManager,
        private ActivityPublisher $activityPublisher,
        private ITimeFactory $timeFactory,
        private LoggerInterface $logger,
        private ContainerInterface $container,
    ) {
    }

    /** A period of a published notice opened, or its missing rounds were created (after the commit). */
    public function assigned(int $courseId, string $uid): void {
        if ($courseId > 0 && $uid !== '') {
            $this->assigned[$courseId][$uid] = true;
        }
    }

    /** A document got a version with rounds for the people assigned now (after the commit). */
    public function versionPublished(int $courseId, int $documentId, int $versionNo): void {
        if ($courseId > 0 && $documentId > 0) {
            $this->versions[$courseId][$documentId] = max($versionNo, $this->versions[$courseId][$documentId] ?? 0);
        }
    }

    /**
     * A reminder ("Reminder – <notice>: please read and confirm by <date>"), sent now: one bell
     * and one activity for one person, replacing their earlier bells of the notice (a new bell,
     * so its email goes out). For NoticeReminderService, which calls it after its claims were
     * written and never under the notice's lock. One reminder covers the whole notice, so it
     * names no document; $dueAt is the person's earliest open due date.
     *
     * The activity goes out only with a delivered bell: an undelivered reminder stays pending and
     * is sent again (the automatic one every hour until a day after the due date), and each try
     * must not add an activity, and possibly its email, of its own.
     *
     * @return bool the bell was delivered (then the activity was published, best effort)
     */
    public function remind(int $courseId, string $uid, int $dueAt): bool {
        if ($courseId <= 0 || $uid === '' || $dueAt <= 0) {
            return false;
        }
        return $this->send($uid, $courseId, self::SUBJECT_REMINDER, ['due_at' => $dueAt], true);
    }

    public function hasPending(): bool {
        return $this->assigned !== [] || $this->versions !== [];
    }

    /**
     * Sends what was noted and forgets it. Never throws.
     *
     * @return int bells sent
     */
    public function flush(): int {
        $assigned = $this->assigned;
        $versions = $this->versions;
        $this->assigned = [];
        $this->versions = [];
        $sent = 0;
        foreach (array_unique(array_merge(array_keys($assigned), array_keys($versions))) as $courseId) {
            try {
                $sent += $this->flushCourse((int)$courseId, $assigned[$courseId] ?? [], $versions[$courseId] ?? []);
            } catch (\Throwable $e) {
                $this->logger->warning('Notice {course}: notifications could not be prepared: {msg}', [
                    'app' => 'learning', 'course' => (int)$courseId, 'msg' => $e->getMessage(),
                ]);
            }
        }
        return $sent;
    }

    /**
     * @param array<string, true> $assigned
     * @param array<int, int> $versions document id => version no
     */
    private function flushCourse(int $courseId, array $assigned, array $versions): int {
        try {
            $notice = $this->noticeMapper->findByCourse($courseId);
        } catch (DoesNotExistException $e) {
            return 0;
        }
        if ($notice->getPublishedAt() === null) {
            return 0;
        }
        /** @var array<string, NoticeAssignment> $active */
        $active = [];
        foreach ($this->assignmentMapper->findByCourse($courseId) as $row) {
            if ($row->getLeftAt() === null) {
                $active[(string)$row->getUserId()] = $row;
            }
        }
        $people = $versions !== [] ? array_keys($active) : array_keys(array_intersect_key($active, $assigned));
        if ($people === []) {
            return 0;
        }
        $current = $this->dues->currentVersions($courseId);
        /** @var array<string, list<NoticeDue>> $rounds uid => rounds of the current period */
        $rounds = [];
        foreach ($this->dueMapper->findByCourseAndUsers($courseId, array_map('strval', $people)) as $due) {
            $uid = (string)$due->getUserId();
            if (isset($active[$uid]) && (int)$due->getPeriodStart() === (int)$active[$uid]->getAssignedAt()) {
                $rounds[$uid][] = $due;
            }
        }

        $open = $this->openDues($courseId, array_values(array_intersect_key($active, array_flip(array_map('strval', $people)))));

        $sent = 0;
        foreach ($people as $uid) {
            $uid = (string)$uid;
            $mine = $rounds[$uid] ?? [];
            $params = [];
            if (isset($assigned[$uid])) {
                // a round of a current version: the period was committed and is the person's now
                $dueAt = self::earliestDue($mine, $current);
                if ($dueAt === null) {
                    continue;
                }
                $subject = self::SUBJECT_ASSIGNED;
            } else {
                // the new versions this person has a round for (rolled back or not theirs: none)
                $hit = [];
                foreach ($mine as $due) {
                    $documentId = (int)$due->getDocumentId();
                    if (isset($versions[$documentId]) && (int)$due->getVersionNo() === $versions[$documentId]) {
                        $hit[$documentId] = $due;
                    }
                }
                if ($hit === []) {
                    continue;
                }
                $dueAt = min(array_map(static fn (NoticeDue $d): int => (int)$d->getDueAt(), $hit));
                // a first version is a new document: nothing the person read before has changed
                $first = array_filter($hit, static fn (NoticeDue $d): bool => (int)$d->getVersionNo() === 1);
                $subject = count($first) === count($hit) ? self::SUBJECT_ASSIGNED : self::SUBJECT_VERSION;
                if (count($hit) === 1) {
                    $due = reset($hit);
                    $params = ['document_id' => (int)$due->getDocumentId(), 'version_no' => (int)$due->getVersionNo()];
                }
            }
            if ($open !== null) {
                $mineOpen = $open[$uid] ?? null;
                if ($mineOpen === null) {
                    continue; // everything confirmed already (back in a group with a valid confirmation)
                }
                // the bell replaces the person's earlier ones, so it names their earliest open date
                $dueAt = $mineOpen['due_at'];
                if (isset($params['document_id']) && $mineOpen['document_ids'] !== [$params['document_id']]) {
                    // more than this document is open: the bell stands for the whole notice
                    $params = [];
                }
            }
            if ($this->send($uid, $courseId, $subject, $params + ['due_at' => $dueAt])) {
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * What each person still has to confirm (NoticeReportService::openDues(), the course list's
     * states). The report service is fetched when it is needed, not injected: it depends on
     * NoticeAssignmentService, which depends on this queue. null = could not be read; the bells
     * then go out with the dates of the rounds (a bell too many beats a missing one).
     *
     * @param list<NoticeAssignment> $rows
     * @return array<string, array{due_at: int, document_ids: list<int>}>|null
     */
    private function openDues(int $courseId, array $rows): ?array {
        try {
            $reports = $this->container->get(NoticeReportService::class);
            if (!$reports instanceof NoticeReportService) {
                throw new \UnexpectedValueException('no report service');
            }
            return $reports->openDues($courseId, $rows);
        } catch (\Throwable $e) {
            $this->logger->warning('Notice {course}: the open rounds could not be read, the bells use the dates of the rounds: {msg}', [
                'app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * The earliest due date of the person's rounds of the current versions.
     *
     * @param list<NoticeDue> $rounds
     * @param array<int, \OCA\Learning\Db\NoticeVersion> $current
     */
    private static function earliestDue(array $rounds, array $current): ?int {
        $earliest = null;
        foreach ($rounds as $due) {
            $version = $current[(int)$due->getDocumentId()] ?? null;
            if ($version === null || (int)$version->getVersionNo() !== (int)$due->getVersionNo()) {
                continue;
            }
            $earliest = $earliest === null ? (int)$due->getDueAt() : min($earliest, (int)$due->getDueAt());
        }
        return $earliest;
    }

    /**
     * One bell and one activity for one person (each on its own: one failing does not stop the other).
     *
     * The new bell replaces the person's earlier bells of the notice: one bell per person and
     * notice, with their earliest open date, so an "assigned" bell or one for several documents
     * never stays next to a newer one with an old date.
     *
     * @param array<string, int> $params besides course_id: due_at, document_id?, version_no?
     * @param bool $activityOnlyWithBell publish the activity only if the bell was delivered (a
     *        reminder, which is retried); otherwise each goes out on its own
     */
    private function send(string $uid, int $courseId, string $subject, array $params, bool $activityOnlyWithBell = false): bool {
        $delivered = false;
        try {
            $old = $this->notificationManager->createNotification();
            $old->setApp('learning')->setUser($uid)->setObject(self::OBJECT_TYPE, (string)$courseId);
            $this->notificationManager->markProcessed($old);
            $notification = $this->notificationManager->createNotification();
            $notification->setApp('learning')
                ->setUser($uid)
                ->setDateTime(new \DateTime('@' . $this->timeFactory->getTime()))
                ->setObject(self::OBJECT_TYPE, (string)$courseId)
                ->setSubject($subject, ['course_id' => $courseId] + $params);
            $this->notificationManager->notify($notification);
            $delivered = true;
        } catch (\Throwable $e) {
            $this->logger->warning('Notice {course}: a notification could not be sent: {msg}', [
                'app' => 'learning', 'course' => $courseId, 'subject' => $subject, 'msg' => $e->getMessage(),
            ]);
        }
        if ($delivered || !$activityOnlyWithBell) {
            // per person, never in bulk: the activity app's bulk path ignores the email default
            $this->activityPublisher->toUser($subject, $uid, $courseId, null, $params);
        }
        return $delivered;
    }
}
