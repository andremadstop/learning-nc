<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * The frozen deadline of one round: person, document, version and assignment period; insert only (learning_notice_dues).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getDocumentId()
 * @method void setDocumentId(int $documentId)
 * @method int getVersionNo()
 * @method void setVersionNo(int $versionNo)
 * @method int getPeriodStart()
 * @method void setPeriodStart(int $periodStart)
 * @method int getStartsAt()
 * @method void setStartsAt(int $startsAt)
 * @method int getDueAt()
 * @method void setDueAt(int $dueAt)
 * @method int getDeadlineDays()
 * @method void setDeadlineDays(int $deadlineDays)
 * @method string getTimezone()
 * @method void setTimezone(string $timezone)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class NoticeDue extends Entity implements \JsonSerializable {
    protected $courseId;
    protected $userId;
    protected $documentId;
    protected $versionNo;
    protected $periodStart;
    protected $startsAt;
    protected $dueAt;
    protected $deadlineDays;
    protected $timezone;
    protected $createdAt;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('courseId', 'integer');
        $this->addType('userId', 'string');
        $this->addType('documentId', 'integer');
        $this->addType('versionNo', 'integer');
        $this->addType('periodStart', 'integer');
        $this->addType('startsAt', 'integer');
        $this->addType('dueAt', 'integer');
        $this->addType('deadlineDays', 'integer');
        $this->addType('timezone', 'string');
        $this->addType('createdAt', 'integer');
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array {
        return [
            'id' => $this->id,
            'course_id' => $this->courseId,
            'user_id' => $this->userId,
            'document_id' => $this->documentId,
            'version_no' => $this->versionNo,
            'period_start' => $this->periodStart,
            'starts_at' => $this->startsAt,
            'due_at' => $this->dueAt,
            'deadline_days' => $this->deadlineDays,
            'timezone' => $this->timezone,
            'created_at' => $this->createdAt,
        ];
    }
}
