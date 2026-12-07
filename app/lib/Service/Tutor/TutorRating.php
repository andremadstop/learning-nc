<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

final class TutorRating {
    public static function forChoice(bool $correct, int $hints, ?string $confidence): int {
        if (!$correct) {
            return 1;
        }

        return $hints > 0 || $confidence === 'unsure' ? 2 : 3;
    }

    public static function forSelf(string $verdict, int $hints): int {
        return match ($verdict) {
            'missed' => 1,
            'partly' => 2,
            'had_it' => $hints > 0 ? 2 : 3,
            default => throw new \InvalidArgumentException('Unknown self-assessment verdict'),
        };
    }
}
