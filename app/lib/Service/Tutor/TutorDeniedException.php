<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

class TutorDeniedException extends \RuntimeException {
    public function __construct(public readonly string $error, public readonly int $http) {
        parent::__construct($error, $http);
    }
}
