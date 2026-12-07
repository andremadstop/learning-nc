<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

final class Candidate {
    /** @param string[] $concepts */
    public function __construct(
        public readonly int $questionId,
        public readonly int $poolId,
        public readonly ?int $itemId,
        public readonly string $type,
        public readonly ?float $retrievability,
        public readonly bool $due,
        public readonly int $box,
        public readonly string $objective,
        public readonly array $concepts,
        public readonly int $textLength,
        public readonly bool $optionsListStyle,
    ) {
    }
}
