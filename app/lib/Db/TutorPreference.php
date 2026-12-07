<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One teaching-form preference of one learner (S20). Deliberately NOT \JsonSerializable: the
 * learner-facing shape (evidence without session ids) is built in LearnerProfileService.
 *
 * @method int getId()
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getPrefKey()
 * @method void setPrefKey(string $prefKey)
 * @method string getPrefValue()
 * @method void setPrefValue(string $prefValue)
 * @method string getValueHash()
 * @method void setValueHash(string $valueHash)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string getSource()
 * @method void setSource(string $source)
 * @method string|null getEvidenceJson()
 * @method void setEvidenceJson(?string $evidenceJson)
 * @method int getSessionCount()
 * @method void setSessionCount(int $sessionCount)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method int|null getAppliedAt()
 * @method void setAppliedAt(?int $appliedAt)
 */
class TutorPreference extends Entity {
    protected $userId;
    protected $courseId;
    protected $prefKey;
    protected $prefValue;
    protected $valueHash;
    protected $status;
    protected $source;
    protected $evidenceJson;
    protected $sessionCount;
    protected $createdAt;
    protected $updatedAt;
    protected $appliedAt;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('userId', 'string');
        $this->addType('courseId', 'integer');
        $this->addType('prefKey', 'string');
        $this->addType('prefValue', 'string');
        $this->addType('valueHash', 'string');
        $this->addType('status', 'string');
        $this->addType('source', 'string');
        $this->addType('evidenceJson', 'string');
        $this->addType('sessionCount', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('updatedAt', 'integer');
        $this->addType('appliedAt', 'integer');
    }
}
