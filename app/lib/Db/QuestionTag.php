<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Question examination objective or concept tag entity.
 *
 * Deliberately NOT \JsonSerializable (like RagChunk): tags are serialized with question data
 * or objective summaries in the service layer.
 *
 * @method int getId()
 * @method int getQuestionId()
 * @method void setQuestionId(int $questionId)
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method string getTagKey()
 * @method void setTagKey(string $tagKey)
 */
class QuestionTag extends Entity {
    protected $questionId;
    protected $kind;
    protected $tagKey;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('questionId', 'integer');
        $this->addType('kind', 'string');
        $this->addType('tagKey', 'string');
    }
}
