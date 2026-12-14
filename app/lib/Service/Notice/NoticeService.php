<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * The settings of a notice course (learning_notices, one row per course).
 */
class NoticeService {
    public const DEFAULT_DEADLINE_DAYS = 10;
    public const MIN_DEADLINE_DAYS = 1;
    public const MAX_DEADLINE_DAYS = 365;

    public function __construct(
        private NoticeMapper $noticeMapper,
        private IAppConfig $appConfig,
        private IConfig $config,
        private ITimeFactory $timeFactory,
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
}
