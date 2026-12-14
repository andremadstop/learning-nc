<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * The assignment ledger: one row per person and notice, reopened on a re-join (learning_notice_assign).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method bool|null getDirect()
 * @method void setDirect(?bool $direct)
 * @method string|null getDisplayName()
 * @method void setDisplayName(?string $displayName)
 * @method int getFirstAssignedAt()
 * @method void setFirstAssignedAt(int $firstAssignedAt)
 * @method int getAssignedAt()
 * @method void setAssignedAt(int $assignedAt)
 * @method int|null getLeftAt()
 * @method void setLeftAt(?int $leftAt)
 * @method string|null getLeftReason()
 * @method void setLeftReason(?string $leftReason)
 * @method string|null getDetectedBy()
 * @method void setDetectedBy(?string $detectedBy)
 */
class NoticeAssignment extends Entity implements \JsonSerializable {
    protected $courseId;
    protected $userId;
    protected $direct;
    protected $displayName;
    protected $firstAssignedAt;
    protected $assignedAt;
    protected $leftAt;
    protected $leftReason;
    protected $detectedBy;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('courseId', 'integer');
        $this->addType('userId', 'string');
        $this->addType('direct', 'boolean');
        $this->addType('displayName', 'string');
        $this->addType('firstAssignedAt', 'integer');
        $this->addType('assignedAt', 'integer');
        $this->addType('leftAt', 'integer');
        $this->addType('leftReason', 'string');
        $this->addType('detectedBy', 'string');
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array {
        return [
            'id' => $this->id,
            'course_id' => $this->courseId,
            'user_id' => $this->userId,
            'direct' => $this->direct,
            'display_name' => $this->displayName,
            'first_assigned_at' => $this->firstAssignedAt,
            'assigned_at' => $this->assignedAt,
            'left_at' => $this->leftAt,
            'left_reason' => $this->leftReason,
            'detected_by' => $this->detectedBy,
        ];
    }
}
