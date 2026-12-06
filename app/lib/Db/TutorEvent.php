<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * AI Tutor session event entity (append-only log).
 *
 * Deliberately NOT \JsonSerializable (like RagChunk): events are serialized with audience
 * scoping in the service layer.
 *
 * @method int getId()
 * @method int getSessionId()
 * @method void setSessionId(int $sessionId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getSeq()
 * @method void setSeq(int $seq)
 * @method string getType()
 * @method void setType(string $type)
 * @method int|null getQuestionId()
 * @method void setQuestionId(?int $questionId)
 * @method string|null getCallId()
 * @method void setCallId(?string $callId)
 * @method string|null getPayloadJson()
 * @method void setPayloadJson(?string $payloadJson)
 * @method string|null getResultJson()
 * @method void setResultJson(?string $resultJson)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class TutorEvent extends Entity {
    protected $sessionId;
    protected $userId;
    protected $seq;
    protected $type;
    protected $questionId;
    protected $callId;
    protected $payloadJson;
    protected $resultJson;
    protected $createdAt;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('sessionId', 'integer');
        $this->addType('userId', 'string');
        $this->addType('seq', 'integer');
        $this->addType('type', 'string');
        $this->addType('questionId', 'integer');
        $this->addType('callId', 'string');
        $this->addType('payloadJson', 'string');
        $this->addType('resultJson', 'string');
        $this->addType('createdAt', 'integer');
    }
}
