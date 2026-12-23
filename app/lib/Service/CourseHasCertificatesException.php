<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

/** The course cannot be deleted while certificates issued in it are still valid. */
class CourseHasCertificatesException extends \RuntimeException {
    public function __construct(private readonly int $certificates) {
        parent::__construct('The course has ' . $certificates . ' valid certificates');
    }

    public function certificates(): int {
        return $this->certificates;
    }
}
