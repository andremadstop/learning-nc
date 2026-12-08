<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

/**
 * The open card's question was deleted or its pool is no longer readable. Thrown inside the tool
 * transaction, so the caller releases the card AFTER the rollback; a reset made before the throw
 * would be rolled back with it and the session would stay stuck on the card.
 */
final class TutorCardGoneException extends TutorDeniedException {
    public function __construct() {
        parent::__construct('card_changed', 409);
    }
}
