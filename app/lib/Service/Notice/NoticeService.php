<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\DocumentService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * The settings of a notice course (learning_notices, one row per course): its text, deadline
 * and reminder days, and publishing.
 *
 * The text and the deadline may change after publishing. A changed deadline applies to the
 * rounds created from then on; rounds already running keep their due date. Both changes are
 * written to the compliance chain with hashes and numbers only, never the text.
 */
class NoticeService {
    public const DEFAULT_DEADLINE_DAYS = 10;
    public const MIN_DEADLINE_DAYS = 1;
    public const MAX_DEADLINE_DAYS = 365;
    public const MAX_BODY_LENGTH = 20000;
    /** Reminder days before the due day: each 0..60, at most this many, stored as "3,0". */
    public const MAX_REMINDER_OFFSET = 60;
    public const MAX_REMINDER_OFFSETS = 5;
    public const DEFAULT_REMINDER_OFFSETS = '3,0';

    public function __construct(
        private NoticeMapper $noticeMapper,
        private IAppConfig $appConfig,
        private IConfig $config,
        private ITimeFactory $timeFactory,
        private NoticeDocumentService $documents,
        private NoticeVersionMapper $versionMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private CourseVideoMapper $videoMapper,
        private DocumentService $documentService,
        private AuditService $auditService,
        private IDBConnection $db,
        private NoticeLock $lock,
        private NoticeAssignmentService $assignments,
        private INotificationManager $notificationManager,
        private LoggerInterface $logger,
        private NoticeReportService $report,
    ) {
    }

    /**
     * The deadline in days a new notice starts with: null = the default (10), else 1..365.
     *
     * @throws \InvalidArgumentException 'invalid_deadline' outside 1..365
     */
    public static function normalizeDeadlineDays(?int $days): int {
        if ($days === null) {
            return self::DEFAULT_DEADLINE_DAYS;
        }
        if ($days < self::MIN_DEADLINE_DAYS || $days > self::MAX_DEADLINE_DAYS) {
            throw new \InvalidArgumentException('invalid_deadline');
        }
        return $days;
    }

    /**
     * Reminder days as stored: unique whole numbers 0..60, largest first, comma-separated.
     * null or empty = the app default (stored as NULL).
     *
     * @param mixed $offsets "3,0", [3, 0] or null
     * @throws NoticeException invalid_reminder_offsets
     */
    public static function normalizeReminderOffsets(mixed $offsets): ?string {
        if ($offsets === null || $offsets === '' || $offsets === []) {
            return null;
        }
        if (is_string($offsets)) {
            $offsets = array_map('trim', explode(',', $offsets));
        }
        if (!is_array($offsets)) {
            throw new NoticeException('invalid_reminder_offsets');
        }
        $days = [];
        foreach ($offsets as $offset) {
            if (is_string($offset) && preg_match('/^\d{1,2}$/D', $offset) === 1) {
                $offset = (int)$offset;
            }
            if (!is_int($offset) || $offset < 0 || $offset > self::MAX_REMINDER_OFFSET) {
                throw new NoticeException('invalid_reminder_offsets');
            }
            $days[$offset] = $offset;
        }
        if (count($days) > self::MAX_REMINDER_OFFSETS) {
            throw new NoticeException('invalid_reminder_offsets');
        }
        rsort($days);
        return implode(',', $days);
    }

    /**
     * The reminder days that apply: the notice's own, else the app value notice_reminder_offsets,
     * else 3 and 0. An unreadable app value counts as the default.
     *
     * @return list<int>
     */
    public function effectiveReminderOffsets(Notice $notice): array {
        $stored = $notice->getReminderOffsets();
        if ($stored === null || $stored === '') {
            $stored = $this->appConfig->getValueString('learning', 'notice_reminder_offsets', self::DEFAULT_REMINDER_OFFSETS);
        }
        try {
            $normalized = self::normalizeReminderOffsets($stored) ?? self::DEFAULT_REMINDER_OFFSETS;
        } catch (NoticeException $e) {
            $normalized = self::DEFAULT_REMINDER_OFFSETS;
        }
        return array_map('intval', explode(',', $normalized));
    }

    /**
     * The timezone a new notice keeps for good: app value notice_timezone, else the system's
     * default_timezone, else UTC (NoticeDeadline::timezone()).
     */
    public function configuredTimezone(): string {
        return NoticeDeadline::timezone(
            $this->appConfig->getValueString('learning', 'notice_timezone', ''),
            $this->config->getSystemValueString('default_timezone', ''),
        );
    }

    /**
     * The settings row of a freshly created notice course: a draft (published_at NULL) with the
     * deadline and a snapshot of the timezone. Runs inside CourseService::create()'s transaction.
     */
    public function createFor(Course $course, int $deadlineDays): Notice {
        $now = $this->timeFactory->getTime();
        $notice = new Notice();
        $notice->setCourseId((int)$course->getId());
        $notice->setBodyMd(null);
        $notice->setBodySha256(null);
        $notice->setDeadlineDays(self::normalizeDeadlineDays($deadlineDays));
        $notice->setTimezone($this->configuredTimezone());
        $notice->setReminderOffsets(null);
        $notice->setPublishedAt(null);
        $notice->setCreatedAt($now);
        $notice->setUpdatedAt($now);
        /** @var Notice $inserted */
        $inserted = $this->noticeMapper->insert($notice);
        return $inserted;
    }

    /**
     * Changes the text, the deadline days or the reminder days (only the keys present in
     * $changes). Instructors of the course; drafts and published notices alike.
     *
     * @param array<string, mixed> $changes body_md (string|null), deadline_days (int), reminder_offsets
     * @return array<string, mixed> the manager view afterwards
     * @throws NoticeException body_too_long, invalid_body, invalid_deadline, invalid_reminder_offsets
     */
    public function update(int $courseId, string $actor, array $changes): array {
        $course = $this->documents->managedNotice($courseId, $actor);
        $notice = $this->noticeOf($course);
        $audits = [];

        if (array_key_exists('body_md', $changes)) {
            $body = $changes['body_md'];
            if ($body !== null && !is_string($body)) {
                throw new NoticeException('invalid_body');
            }
            $body = $body === null || trim($body) === '' ? null : $body;
            if ($body !== null && (!mb_check_encoding($body, 'UTF-8') || mb_strlen($body) > self::MAX_BODY_LENGTH)) {
                throw new NoticeException('body_too_long', 400, ['max' => self::MAX_BODY_LENGTH]);
            }
            $sha = $body === null ? null : hash('sha256', $body);
            if ($sha !== $notice->getBodySha256()) {
                $audits[] = [ComplianceEventTypes::NOTICE_TEXT_CHANGED, [
                    'course_id' => $courseId,
                    'body_sha256' => $sha,
                    'previous_sha256' => $notice->getBodySha256(),
                ]];
                $notice->setBodyMd($body);
                $notice->setBodySha256($sha);
            }
        }
        if (array_key_exists('deadline_days', $changes)) {
            $days = $changes['deadline_days'];
            if (is_string($days) && preg_match('/^\d{1,3}$/D', $days) === 1) {
                $days = (int)$days;
            }
            if (!is_int($days)) {
                throw new NoticeException('invalid_deadline');
            }
            try {
                $days = self::normalizeDeadlineDays($days);
            } catch (\InvalidArgumentException $e) {
                throw new NoticeException('invalid_deadline');
            }
            if ($days !== (int)$notice->getDeadlineDays()) {
                $audits[] = [ComplianceEventTypes::NOTICE_DEADLINE_CHANGED, [
                    'course_id' => $courseId,
                    'old' => (int)$notice->getDeadlineDays(),
                    'new' => $days,
                ]];
                $notice->setDeadlineDays($days);
            }
        }
        if (array_key_exists('reminder_offsets', $changes)) {
            $notice->setReminderOffsets(self::normalizeReminderOffsets($changes['reminder_offsets']));
        }

        $notice->setUpdatedAt($this->timeFactory->getTime());
        $db = $this->db;
        $db->beginTransaction();
        try {
            $this->noticeMapper->update($notice);
            foreach ($audits as [$event, $context]) {
                $this->auditService->logComplianceEvent($event, $actor, $context);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $this->managerView($courseId, $actor);
    }

    /**
     * Publishes the draft. It needs at least one document. Everyone assigned so far gets access
     * and their rounds now (NoticeAssignmentService::reconcileLocked()), and a bell and an
     * activity once the lock is released (NoticeNotificationQueue via NoticeLock): a failing
     * notification backend is logged and never undoes the publication.
     *
     * Under the notice's lock, so an upload or an assignment running at the same moment cannot
     * slip between the publication and the rounds it creates.
     *
     * @return array<string, mixed> the manager view afterwards
     * @throws NoticeException no_document (400), already_published (409), busy (409)
     */
    public function publish(int $courseId, string $actor): array {
        $course = $this->documents->managedNotice($courseId, $actor);
        $this->lock->run($courseId, function () use ($course, $courseId, $actor): void {
            $notice = $this->noticeOf($course);
            if ($notice->getPublishedAt() !== null) {
                throw new NoticeException('already_published', 409);
            }
            $documentCount = count($this->currentDocuments($courseId));
            if ($documentCount === 0) {
                throw new NoticeException('no_document');
            }
            $now = $this->timeFactory->getTime();
            $db = $this->db;
            $db->beginTransaction();
            try {
                if ($this->noticeMapper->markPublished($courseId, $now, $actor) === 0) {
                    throw new NoticeException('already_published', 409);
                }
                $this->auditService->logComplianceEvent(ComplianceEventTypes::NOTICE_PUBLISHED, $actor, [
                    'course_id' => $courseId,
                    'document_count' => $documentCount,
                ]);
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            $notice->setPublishedAt($now);
            $notice->setPublishedBy($actor);
            $this->assignments->reconcileLocked($course, $notice);
        });
        return $this->managerView($courseId, $actor);
    }

    /**
     * After a learner confirmed a document (VideoProgressController::documentRead): once nothing
     * of this notice is open for them any more, their notice notifications are done. While another
     * document is still open the bell stays (Codex review: confirming one of two documents took the
     * reminder of the other away, and its delivered slot never rang again). Nothing for a normal
     * course. Best effort: a failure is logged and never changes the confirmation.
     */
    public function afterConfirm(int $courseId, string $userId): void {
        try {
            $this->noticeMapper->findByCourse($courseId);
        } catch (DoesNotExistException $e) {
            return; // not a notice
        }
        try {
            $assignment = $this->assignmentMapper->findByCourseAndUser($courseId, $userId);
            if ($this->report->openDues($courseId, [$assignment]) !== []) {
                return; // something else is still open: the bell keeps reminding of it
            }
            $notification = $this->notificationManager->createNotification();
            $notification->setApp('learning')
                ->setUser($userId)
                ->setObject('notice', (string)$courseId);
            $this->notificationManager->markProcessed($notification);
        } catch (\Throwable $e) {
            $this->logger->warning('Notice notifications could not be marked done: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
        }
    }

    /**
     * Everything the instructors of the notice edit: text, deadline, reminder days, state, the
     * documents with their current version, how many people are assigned and how many of them still
     * wait for their access.
     *
     * @return array<string, mixed>
     */
    public function managerView(int $courseId, string $actor): array {
        $course = $this->documents->managedNotice($courseId, $actor);
        $notice = $this->noticeOf($course);
        $listed = [];
        foreach ($this->documentService->listDocuments($courseId, true) as $row) {
            $listed[(int)$row['id']] = $row;
        }
        $content = $this->videoMapper->findDocumentRowsByCourse($courseId);
        $documents = [];
        foreach ($this->currentDocuments($courseId) as $documentId => $version) {
            $row = $listed[$documentId] ?? null;
            if ($row === null) {
                continue;
            }
            $video = $content[$documentId] ?? null;
            $documents[] = [
                'document_id' => $documentId,
                'content_id' => $video !== null ? (int)$video->getId() : null,
                'title' => $video !== null ? ($video->getTitle() ?? $row['file_name']) : $row['file_name'],
                'file_name' => $row['file_name'],
                'file_type' => $row['file_type'],
                'file_size' => $row['file_size'],
                'downloadable' => $row['downloadable'],
                'unavailable_reason' => $row['unavailable_reason'],
                'version' => $this->documents->projectVersion($version),
            ];
        }
        return [
            'course_id' => $courseId,
            'body_md' => $notice->getBodyMd(),
            'body_sha256' => $notice->getBodySha256(),
            'deadline_days' => (int)$notice->getDeadlineDays(),
            'timezone' => (string)$notice->getTimezone(),
            'reminder_offsets' => $notice->getReminderOffsets(),
            'effective_reminder_offsets' => $this->effectiveReminderOffsets($notice),
            'published_at' => $notice->getPublishedAt(),
            'sync_error' => $notice->getSyncError(),
            'active_assignees' => $this->assignmentMapper->countActive($courseId),
            // of these: no access yet, setting it up failed and is tried again
            'pending_access' => count($this->assignments->pendingAccess($notice)),
            'max_upload_mb' => $this->documents->uploadLimitMb(),
            'max_body_length' => self::MAX_BODY_LENGTH,
            'documents' => $documents,
        ];
    }

    /**
     * The newest version of every listed document of the notice.
     *
     * @return array<int, \OCA\Learning\Db\NoticeVersion> document id => newest version
     */
    private function currentDocuments(int $courseId): array {
        $latest = $this->versionMapper->latestByCourse($courseId);
        $listed = [];
        foreach ($this->documentService->listDocuments($courseId, true) as $row) {
            $listed[(int)$row['id']] = true;
        }
        return array_filter($latest, static fn (int $documentId): bool => isset($listed[$documentId]), ARRAY_FILTER_USE_KEY);
    }

    private function noticeOf(Course $course): Notice {
        try {
            return $this->noticeMapper->findByCourse((int)$course->getId());
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_a_notice', 404);
        }
    }
}
