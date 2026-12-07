<?php
declare(strict_types=1);
namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Nextcloud folder a course lead assigned to the voice tutor.
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getOwnerUid()
 * @method void setOwnerUid(string $ownerUid)
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method string getFolderName()
 * @method void setFolderName(string $folderName)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string|null getErrorCode()
 * @method void setErrorCode(?string $errorCode)
 * @method int getChunkCount()
 * @method void setChunkCount(int $chunkCount)
 * @method int getFileCount()
 * @method void setFileCount(int $fileCount)
 * @method int getSkippedCount()
 * @method void setSkippedCount(int $skippedCount)
 * @method string|null getFingerprint()
 * @method void setFingerprint(?string $fingerprint)
 * @method int|null getLastIndexedAt()
 * @method void setLastIndexedAt(?int $lastIndexedAt)
 * @method int|null getLastCheckedAt()
 * @method void setLastCheckedAt(?int $lastCheckedAt)
 * @method int|null getClaimedAt()
 * @method void setClaimedAt(?int $claimedAt)
 * @method int|null getRequestedAt()
 * @method void setRequestedAt(?int $requestedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 *
 * Deliberately NOT \JsonSerializable and without jsonSerialize(): the file id and the owner's uid
 * go to no response. KnowledgeFolderService::project() builds the view for course leads.
 */
class KnowledgeFolder extends Entity {
    protected $courseId;
    protected $ownerUid;
    protected $fileId;
    protected $folderName;
    protected $status;
    protected $errorCode;
    protected $chunkCount;
    protected $fileCount;
    protected $skippedCount;
    protected $fingerprint;
    protected $lastIndexedAt;
    protected $lastCheckedAt;
    protected $claimedAt;
    protected $requestedAt;
    protected $createdAt;
    protected $updatedAt;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('courseId', 'integer');
        $this->addType('fileId', 'integer');
        $this->addType('chunkCount', 'integer');
        $this->addType('fileCount', 'integer');
        $this->addType('skippedCount', 'integer');
        $this->addType('lastIndexedAt', 'integer');
        $this->addType('lastCheckedAt', 'integer');
        $this->addType('claimedAt', 'integer');
        $this->addType('requestedAt', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('updatedAt', 'integer');
    }
}
