<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One published version of a notice document; rows are only ever inserted (learning_notice_versions).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method int getDocumentId()
 * @method void setDocumentId(int $documentId)
 * @method int getVersionNo()
 * @method void setVersionNo(int $versionNo)
 * @method string getReason()
 * @method void setReason(string $reason)
 * @method string|null getDocVersion()
 * @method void setDocVersion(?string $docVersion)
 * @method string getContentSha256()
 * @method void setContentSha256(string $contentSha256)
 * @method int|null getFileSize()
 * @method void setFileSize(?int $fileSize)
 * @method string|null getFileName()
 * @method void setFileName(?string $fileName)
 * @method string|null getBlobRef()
 * @method void setBlobRef(?string $blobRef)
 * @method string|null getChangeNote()
 * @method void setChangeNote(?string $changeNote)
 * @method int getPublishedAt()
 * @method void setPublishedAt(int $publishedAt)
 * @method string|null getPublishedBy()
 * @method void setPublishedBy(?string $publishedBy)
 */
class NoticeVersion extends Entity implements \JsonSerializable {
    protected $courseId;
    protected $documentId;
    protected $versionNo;
    protected $reason;
    protected $docVersion;
    protected $contentSha256;
    protected $fileSize;
    protected $fileName;
    protected $blobRef;
    protected $changeNote;
    protected $publishedAt;
    protected $publishedBy;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('courseId', 'integer');
        $this->addType('documentId', 'integer');
        $this->addType('versionNo', 'integer');
        $this->addType('reason', 'string');
        $this->addType('docVersion', 'string');
        $this->addType('contentSha256', 'string');
        $this->addType('fileSize', 'integer');
        $this->addType('fileName', 'string');
        $this->addType('blobRef', 'string');
        $this->addType('changeNote', 'string');
        $this->addType('publishedAt', 'integer');
        $this->addType('publishedBy', 'string');
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array {
        return [
            'id' => $this->id,
            'course_id' => $this->courseId,
            'document_id' => $this->documentId,
            'version_no' => $this->versionNo,
            'reason' => $this->reason,
            'doc_version' => $this->docVersion,
            'content_sha256' => $this->contentSha256,
            'file_size' => $this->fileSize,
            'file_name' => $this->fileName,
            'blob_ref' => $this->blobRef,
            'change_note' => $this->changeNote,
            'published_at' => $this->publishedAt,
            'published_by' => $this->publishedBy,
        ];
    }
}
