<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

class TutorDeniedException extends \RuntimeException {
    /** @param 400|403|404|409|422|423|429|503 $http */
    public function __construct(public readonly string $error, public readonly int $http) {
        parent::__construct($error, $http);
    }
}
