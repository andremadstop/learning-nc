<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * AI Tutor misconception entity.
 *
 * Deliberately NOT \JsonSerializable (like RagChunk): misconception summaries with audience
 * scoping are built in the service layer.
 *
 * @method int getId()
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int|null getCourseId()
 * @method void setCourseId(?int $courseId)
 * @method string getConceptKey()
 * @method void setConceptKey(string $conceptKey)
 * @method string getConceptHash()
 * @method void setConceptHash(string $conceptHash)
 * @method int getQuestionId()
 * @method void setQuestionId(int $questionId)
 * @method int|null getOptionPosition()
 * @method void setOptionPosition(?int $optionPosition)
 * @method string getSource()
 * @method void setSource(string $source)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 * @method int getSeenCount()
 * @method void setSeenCount(int $seenCount)
 * @method int getFirstSeen()
 * @method void setFirstSeen(int $firstSeen)
 * @method int getLastSeen()
 * @method void setLastSeen(int $lastSeen)
 * @method int|null getResolvedAt()
 * @method void setResolvedAt(?int $resolvedAt)
 * @method int getCorrectStreak()
 * @method void setCorrectStreak(int $correctStreak)
 */
class TutorMisconception extends Entity {
    protected $userId;
    protected $courseId;
    protected $conceptKey;
    protected $conceptHash;
    protected $questionId;
    protected $optionPosition;
    protected $source;
    protected $note;
    protected $seenCount;
    protected $firstSeen;
    protected $lastSeen;
    protected $resolvedAt;
    protected $correctStreak;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('userId', 'string');
        $this->addType('courseId', 'integer');
        $this->addType('conceptKey', 'string');
        $this->addType('conceptHash', 'string');
        $this->addType('questionId', 'integer');
        $this->addType('optionPosition', 'integer');
        $this->addType('source', 'string');
        $this->addType('note', 'string');
        $this->addType('seenCount', 'integer');
        $this->addType('firstSeen', 'integer');
        $this->addType('lastSeen', 'integer');
        $this->addType('resolvedAt', 'integer');
        $this->addType('correctStreak', 'integer');
    }
}
