<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * What a notice bell or activity shows, read when it is rendered (Notifier, Activity\Provider):
 * the course title, the excerpt of the explanatory text (NoticeTextExcerpt) and whether the bell
 * still matters for its recipient. Cached per request and per notice and person, like
 * Provider::announcementTitle().
 *
 * States, checked in this order:
 *  - gone: the notice (or its course) no longer exists or is not published;
 *  - left: the person is not assigned now; they keep the subject but see no text;
 *  - superseded: the bell names a document version that is no longer the newest (or the document
 *    is gone);
 *  - confirmed: everything the person has to confirm is confirmed (the course list's state,
 *    NoticeReportService::learnerSummaries());
 *  - active.
 * The excerpt is there for an assigned person only (superseded, confirmed, active), never for
 * someone who left or a notice that is gone.
 */
class NoticeNotificationContent {
    public const GONE = 'gone';
    public const SUPERSEDED = 'superseded';
    public const LEFT = 'left';
    public const CONFIRMED = 'confirmed';
    public const ACTIVE = 'active';

    /** @var array<string, array{state: string, title: string, excerpt: string|null, timezone: string}> */
    private array $cache = [];

    public function __construct(
        private NoticeMapper $noticeMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private NoticeVersionMapper $versionMapper,
        private CourseMapper $courseMapper,
        private NoticeReportService $reports,
        private IDateTimeFormatter $dateTimeFormatter,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{state: string, title: string, excerpt: string|null, timezone: string}
     */
    public function view(int $courseId, string $uid, ?int $documentId = null, ?int $versionNo = null): array {
        $key = $courseId . "\0" . $uid . "\0" . ($documentId ?? '') . "\0" . ($versionNo ?? '');
        return $this->cache[$key] ??= $this->read($courseId, $uid, $documentId, $versionNo);
    }

    /**
     * The due date as the bell and the activity show it: the date in the notice's timezone (the
     * day the deadline ends there, as the notice itself and the course list show it), in the
     * reader's language. '' without a date.
     */
    public function formatDue(int $dueAt, string $timezone, IL10N $l): string {
        if ($dueAt <= 0) {
            return '';
        }
        try {
            $zone = new \DateTimeZone(NoticeDeadline::timezone($timezone));
            return $this->dateTimeFormatter->formatDate($dueAt, 'long', $zone, $l);
        } catch (\Throwable $e) {
            return (new \DateTimeImmutable('@' . $dueAt))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        }
    }

    /**
     * @return array{state: string, title: string, excerpt: string|null, timezone: string}
     */
    private function read(int $courseId, string $uid, ?int $documentId, ?int $versionNo): array {
        $view = ['state' => self::GONE, 'title' => '', 'excerpt' => null, 'timezone' => NoticeDeadline::FALLBACK_TIMEZONE];
        if ($courseId <= 0 || $uid === '') {
            return $view;
        }
        try {
            $notice = $this->noticeMapper->findByCourse($courseId);
            $view['title'] = (string)$this->courseMapper->findById($courseId)->getTitle();
        } catch (DoesNotExistException $e) {
            return $view;
        } catch (\Throwable $e) {
            $this->logger->warning('Notice {course}: a notification could not be read: {msg}', ['app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage()]);
            return $view;
        }
        $view['timezone'] = NoticeDeadline::timezone((string)$notice->getTimezone());
        if ($notice->getPublishedAt() === null) {
            return $view;
        }
        try {
            $assignment = $this->assignmentMapper->findByCourseAndUser($courseId, $uid);
        } catch (DoesNotExistException $e) {
            $assignment = null;
        }
        if ($assignment === null || $assignment->getLeftAt() !== null) {
            $view['state'] = self::LEFT;
            return $view;
        }
        if ($documentId !== null) {
            $latest = $this->versionMapper->findLatest($courseId, $documentId);
            if ($latest === null || (int)$latest->getVersionNo() > (int)$versionNo) {
                $view['state'] = self::SUPERSEDED;
                $view['excerpt'] = NoticeTextExcerpt::fromMarkdown($notice->getBodyMd());
                return $view;
            }
        }
        // from here on the person is assigned: the text is theirs to read (the activity stream
        // shows it also once the bell is done)
        $view['excerpt'] = NoticeTextExcerpt::fromMarkdown($notice->getBodyMd());
        $summary = $this->reports->learnerSummaries($uid, [$courseId])[$courseId] ?? null;
        $view['state'] = $summary !== null && $summary['notice_state'] === self::CONFIRMED ? self::CONFIRMED : self::ACTIVE;
        return $view;
    }
}
