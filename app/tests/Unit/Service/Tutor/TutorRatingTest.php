<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\Tutor\TutorRating;
use PHPUnit\Framework\TestCase;

final class TutorRatingTest extends TestCase {
    public function testChoiceRatingTableNeverReturnsEasy(): void {
        $cases = [
            [0, 'sure', 3], [0, 'unsure', 2], [0, null, 3],
            [1, 'sure', 2], [1, 'unsure', 2], [1, null, 2],
            [2, 'sure', 2], [2, 'unsure', 2], [2, null, 2],
            [3, 'sure', 2], [3, 'unsure', 2], [3, null, 2],
        ];
        foreach ($cases as [$hints, $confidence, $expected]) {
            self::assertSame(1, TutorRating::forChoice(false, $hints, $confidence));
            self::assertSame($expected, TutorRating::forChoice(true, $hints, $confidence));
        }
    }

    public function testSelfAssessmentRatingTableNeverReturnsEasy(): void {
        foreach ([[0, 3], [1, 2], [2, 2], [3, 2]] as [$hints, $hadItRating]) {
            self::assertSame(1, TutorRating::forSelf('missed', $hints));
            self::assertSame(2, TutorRating::forSelf('partly', $hints));
            self::assertSame($hadItRating, TutorRating::forSelf('had_it', $hints));
        }
    }

    public function testUnknownSelfAssessmentDoesNotBecomeAReview(): void {
        $this->expectException(\InvalidArgumentException::class);
        TutorRating::forSelf('easy', 0);
    }
}
