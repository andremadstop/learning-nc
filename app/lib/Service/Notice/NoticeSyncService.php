<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\NoticeMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Brings notices in line with the groups and the files: the linked groups' members
 * (NoticeAssignmentService::reconcileLocked) and changes made to the documents in Files
 * (NoticeDocumentService::detectExternalChangesLocked), both under the notice's lock, taken once.
 *
 * The sync job (every 15 minutes) is the source of truth for user backends that send no group
 * events (LDAP, SAML, OIDC): what it finds carries the time it was found, up to 15 minutes after
 * the change. It works through the published notices of courses that are not archived, one at a
 * time and each on its own (one failing notice never stops the others), for at most 60 seconds per
 * run; where it stopped is kept in the app value notice_sync_cursor and the next run goes on from
 * there. A notice whose lock is taken is left to the next run.
 */
class NoticeSyncService {
    public const CURSOR_KEY = 'notice_sync_cursor';
    public const BUDGET_SECONDS = 60;
    private const BATCH = 200;

    public function __construct(
        private NoticeAssignmentService $assignments,
        private NoticeDocumentService $documents,
        private NoticeMapper $noticeMapper,
        private NoticeLock $lock,
        private IAppConfig $appConfig,
        private ITimeFactory $timeFactory,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * "Sync now" of an instructor: groups and files of this notice, waiting for its lock. Does not
     * count a missing group's runs (only the job does).
     *
     * @return array{opened: int, closed: int, versions: int}
     * @throws NoticeException not_a_notice (404), archived (409), busy (409)
     */
    public function syncNow(int $courseId, string $actor): array {
        $course = $this->documents->managedNotice($courseId, $actor);
        if ($course->getStatus() === 'archived') {
            throw new NoticeException('archived', 409);
        }
        return $this->lock->run($courseId, fn (): array => $this->syncLocked($course, NoticeAssignmentService::DETECTED_ACTION));
    }

    /**
     * One run of the sync job.
     *
     * @return array{courses: int, skipped: int, failed: int, done: bool} done = every notice was reached
     */
    public function runBatch(): array {
        $started = $this->timeFactory->getTime();
        $cursor = $this->cursor();
        $stats = ['courses' => 0, 'skipped' => 0, 'failed' => 0, 'done' => false];
        while (true) {
            $ids = $this->noticeMapper->findSyncableCourseIds($cursor, self::BATCH);
            if ($ids === []) {
                $stats['done'] = true;
                $this->setCursor(0);
                return $stats;
            }
            foreach ($ids as $courseId) {
                if ($this->timeFactory->getTime() - $started >= self::BUDGET_SECONDS) {
                    $this->setCursor($cursor);
                    return $stats;
                }
                $cursor = $courseId;
                try {
                    $course = $this->assignments->syncableCourse($courseId);
                    if ($course === null) {
                        continue;
                    }
                    $ran = $this->lock->tryRun($courseId, function () use ($course): void {
                        $this->syncLocked($course, NoticeAssignmentService::DETECTED_JOB);
                    });
                    if ($ran) {
                        $stats['courses']++;
                    } else {
                        $stats['skipped']++;
                    }
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    $this->logger->warning('Notice {course}: the sync failed and is retried on the next run: {msg}', [
                        'app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * @return array{opened: int, closed: int, versions: int}
     */
    private function syncLocked(Course $course, string $detectedBy): array {
        $notice = $this->assignments->noticeOf($course);
        $result = $this->assignments->reconcileLocked($course, $notice, $detectedBy);
        $result['versions'] = $notice->getPublishedAt() !== null ? $this->documents->detectExternalChangesLocked($course) : 0;
        return $result;
    }

    private function cursor(): int {
        try {
            return max(0, $this->appConfig->getValueInt('learning', self::CURSOR_KEY, 0));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function setCursor(int $courseId): void {
        try {
            $this->appConfig->setValueInt('learning', self::CURSOR_KEY, $courseId);
        } catch (\Throwable $e) {
            $this->logger->warning('Notice sync cursor could not be stored: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
        }
    }
}
