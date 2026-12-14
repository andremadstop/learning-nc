<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A group assigned to a notice; its members are assigned as long as the link exists (learning_notice_groups).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getGroupId()
 * @method void setGroupId(string $groupId)
 * @method string|null getLinkedBy()
 * @method void setLinkedBy(?string $linkedBy)
 * @method int getLinkedAt()
 * @method void setLinkedAt(int $linkedAt)
 * @method int|null getMissingSince()
 * @method void setMissingSince(?int $missingSince)
 * @method int getMissingRuns()
 * @method void setMissingRuns(int $missingRuns)
 */
class NoticeGroup extends Entity implements \JsonSerializable {
    protected $courseId;
    protected $groupId;
    protected $linkedBy;
    protected $linkedAt;
    protected $missingSince;
    protected $missingRuns;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('courseId', 'integer');
        $this->addType('groupId', 'string');
        $this->addType('linkedBy', 'string');
        $this->addType('linkedAt', 'integer');
        $this->addType('missingSince', 'integer');
        $this->addType('missingRuns', 'integer');
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array {
        return [
            'id' => $this->id,
            'course_id' => $this->courseId,
            'group_id' => $this->groupId,
            'linked_by' => $this->linkedBy,
            'linked_at' => $this->linkedAt,
            'missing_since' => $this->missingSince,
            'missing_runs' => $this->missingRuns,
        ];
    }
}
