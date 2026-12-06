<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\Entity;

/**
 * AI Tutor session entity.
 *
 * Deliberately NOT \JsonSerializable (like RagChunk): session serialization with audience checks
 * is built in the service layer to prevent accidental state or token leakage.
 *
 * @method int getId()
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int|null getCourseId()
 * @method void setCourseId(?int $courseId)
 * @method int|null getPoolId()
 * @method void setPoolId(?int $poolId)
 * @method string getMode()
 * @method void setMode(string $mode)
 * @method string|null getFocusKey()
 * @method void setFocusKey(?string $focusKey)
 * @method string getChannel()
 * @method void setChannel(string $channel)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string getPhase()
 * @method void setPhase(string $phase)
 * @method int|null getCurrentQuestionId()
 * @method void setCurrentQuestionId(?int $currentQuestionId)
 * @method int|null getCurrentItemId()
 * @method void setCurrentItemId(?int $currentItemId)
 * @method string|null getCurrentFormat()
 * @method void setCurrentFormat(?string $currentFormat)
 * @method string|null getOptionOrder()
 * @method void setOptionOrder(?string $optionOrder)
 * @method int|null getItemIssuedAt()
 * @method void setItemIssuedAt(?int $itemIssuedAt)
 * @method int getAttemptsOnItem()
 * @method void setAttemptsOnItem(int $attemptsOnItem)
 * @method int getHintsUsed()
 * @method void setHintsUsed(int $hintsUsed)
 * @method string|null getConfidence()
 * @method void setConfidence(?string $confidence)
 * @method string|null getLastCheckJson()
 * @method void setLastCheckJson(?string $lastCheckJson)
 * @method int getCardsDone()
 * @method void setCardsDone(int $cardsDone)
 * @method int getCardsFirstTry()
 * @method void setCardsFirstTry(int $cardsFirstTry)
 * @method int getSureTotal()
 * @method void setSureTotal(int $sureTotal)
 * @method int getSureCorrect()
 * @method void setSureCorrect(int $sureCorrect)
 * @method int getNewInSession()
 * @method void setNewInSession(int $newInSession)
 * @method string getRecentJson()
 * @method void setRecentJson(string $recentJson)
 * @method int getConsentEpoch()
 * @method void setConsentEpoch(int $consentEpoch)
 * @method string|null getGoalJson()
 * @method void setGoalJson(?string $goalJson)
 * @method string|null getSummaryJson()
 * @method void setSummaryJson(?string $summaryJson)
 * @method string|null getLockedReason()
 * @method void setLockedReason(?string $lockedReason)
 * @method int getStartedAt()
 * @method void setStartedAt(int $startedAt)
 * @method int getLastActivityAt()
 * @method void setLastActivityAt(int $lastActivityAt)
 * @method int|null getEndedAt()
 * @method void setEndedAt(?int $endedAt)
 */
class TutorSession extends Entity {
    protected $userId;
    protected $courseId;
    protected $poolId;
    protected $mode;
    protected $focusKey;
    protected $channel;
    protected $status;
    protected $phase;
    protected $currentQuestionId;
    protected $currentItemId;
    protected $currentFormat;
    protected $optionOrder;
    protected $itemIssuedAt;
    protected $attemptsOnItem;
    protected $hintsUsed;
    protected $confidence;
    protected $lastCheckJson;
    protected $cardsDone;
    protected $cardsFirstTry;
    protected $sureTotal;
    protected $sureCorrect;
    protected $newInSession;
    protected $recentJson;
    protected $consentEpoch;
    protected $goalJson;
    protected $summaryJson;
    protected $lockedReason;
    protected $startedAt;
    protected $lastActivityAt;
    protected $endedAt;

    public function __construct() {
        $this->addType('id', 'integer');
        $this->addType('userId', 'string');
        $this->addType('courseId', 'integer');
        $this->addType('poolId', 'integer');
        $this->addType('mode', 'string');
        $this->addType('focusKey', 'string');
        $this->addType('channel', 'string');
        $this->addType('status', 'string');
        $this->addType('phase', 'string');
        $this->addType('currentQuestionId', 'integer');
        $this->addType('currentItemId', 'integer');
        $this->addType('currentFormat', 'string');
        $this->addType('optionOrder', 'string');
        $this->addType('itemIssuedAt', 'integer');
        $this->addType('attemptsOnItem', 'integer');
        $this->addType('hintsUsed', 'integer');
        $this->addType('confidence', 'string');
        $this->addType('lastCheckJson', 'string');
        $this->addType('cardsDone', 'integer');
        $this->addType('cardsFirstTry', 'integer');
        $this->addType('sureTotal', 'integer');
        $this->addType('sureCorrect', 'integer');
        $this->addType('newInSession', 'integer');
        $this->addType('recentJson', 'string');
        $this->addType('consentEpoch', 'integer');
        $this->addType('goalJson', 'string');
        $this->addType('summaryJson', 'string');
        $this->addType('lockedReason', 'string');
        $this->addType('startedAt', 'integer');
        $this->addType('lastActivityAt', 'integer');
        $this->addType('endedAt', 'integer');
    }
}
