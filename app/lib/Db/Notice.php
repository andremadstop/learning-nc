<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * The settings of a notice course, 1:1 with the course (learning_notices).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string|null getBodyMd()
 * @method void setBodyMd(?string $bodyMd)
 * @method string|null getBodySha256()
 * @method void setBodySha256(?string $bodySha256)
 * @method int getDeadlineDays()
 * @method void setDeadlineDays(int $deadlineDays)
 * @method string getTimezone()
 * @method void setTimezone(string $timezone)
 * @method string|null getReminderOffsets()
 * @method void setReminderOffsets(?string $reminderOffsets)
 * @method int|null getPublishedAt()
 * @method void setPublishedAt(?int $publishedAt)
 * @method string|null getPublishedBy()
 * @method void setPublishedBy(?string $publishedBy)
 * @method int|null getLastManualRemindAt()
 * @method void setLastManualRemindAt(?int $lastManualRemindAt)
 * @method string|null getSyncError()
 * @method void setSyncError(?string $syncError)
 * @method int|null getSyncErrorAt()
 * @method void setSyncErrorAt(?int $syncErrorAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Notice extends Entity implements \JsonSerializable {
    protected $courseId;
    protected $bodyMd;
    protected $bodySha256;
    protected $deadlineDays;
    protected $timezone;
    protected $reminderOffsets;
    protected $publishedAt;
    protected $publishedBy;
    protected $lastManualRemindAt;
    protected $syncError;
    protected $syncErrorAt;
    protected $createdAt;
    protected $updatedAt;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('courseId', 'integer');
        $this->addType('bodyMd', 'string');
        $this->addType('bodySha256', 'string');
        $this->addType('deadlineDays', 'integer');
        $this->addType('timezone', 'string');
        $this->addType('reminderOffsets', 'string');
        $this->addType('publishedAt', 'integer');
        $this->addType('publishedBy', 'string');
        $this->addType('lastManualRemindAt', 'integer');
        $this->addType('syncError', 'string');
        $this->addType('syncErrorAt', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('updatedAt', 'integer');
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array {
        return [
            'id' => $this->id,
            'course_id' => $this->courseId,
            'body_md' => $this->bodyMd,
            'body_sha256' => $this->bodySha256,
            'deadline_days' => $this->deadlineDays,
            'timezone' => $this->timezone,
            'reminder_offsets' => $this->reminderOffsets,
            'published_at' => $this->publishedAt,
            'published_by' => $this->publishedBy,
            'last_manual_remind_at' => $this->lastManualRemindAt,
            'sync_error' => $this->syncError,
            'sync_error_at' => $this->syncErrorAt,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
