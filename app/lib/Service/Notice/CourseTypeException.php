<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

/**
 * The action belongs to the other course type: exam, training, certificate, game, pool and
 * self-enrolment settings do not exist on a notice course. Controllers answer 409
 * {error: 'not_for_notice'}.
 */
class CourseTypeException extends \RuntimeException {
    public const CODE = 'not_for_notice';

    public function __construct(string $message = 'Not available for a notice course') {
        parent::__construct($message);
    }
}
