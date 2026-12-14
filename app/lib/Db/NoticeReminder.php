<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A claimed reminder slot of one due row; delivered_at proves the delivery (learning_notice_reminders).
 *
 * @method int getDueId()
 * @method void setDueId(int $dueId)
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getSlot()
 * @method void setSlot(string $slot)
 * @method int getSentAt()
 * @method void setSentAt(int $sentAt)
 * @method int|null getDeliveredAt()
 * @method void setDeliveredAt(?int $deliveredAt)
 */
class NoticeReminder extends Entity implements \JsonSerializable {
    protected $dueId;
    protected $courseId;
    protected $userId;
    protected $slot;
    protected $sentAt;
    protected $deliveredAt;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('dueId', 'integer');
        $this->addType('courseId', 'integer');
        $this->addType('userId', 'string');
        $this->addType('slot', 'string');
        $this->addType('sentAt', 'integer');
        $this->addType('deliveredAt', 'integer');
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array {
        return [
            'id' => $this->id,
            'due_id' => $this->dueId,
            'course_id' => $this->courseId,
            'user_id' => $this->userId,
            'slot' => $this->slot,
            'sent_at' => $this->sentAt,
            'delivered_at' => $this->deliveredAt,
        ];
    }
}
