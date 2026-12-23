<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\ExamScore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** 79.6 % was rounded to 80 % and passed an exam with a pass mark of 80 %. */
final class ExamScoreTest extends TestCase {
    /** @return array<string, array{int, int, int}> */
    public static function results(): array {
        return [
            'just below the mark' => [199, 250, 79],   // 79.6
            'exactly on it' => [8, 10, 80],
            'two thirds' => [2, 3, 66],
            'all' => [7, 7, 100],
            'one missing of many' => [999, 1000, 99],
            'no questions' => [0, 0, 0],
        ];
    }

    #[DataProvider('results')]
    public function testAPercentageIsNeverRoundedUp(int $correct, int $total, int $expected): void {
        $this->assertSame($expected, ExamScore::percent($correct, $total));
    }

    /** What is shown decides the same as the exact fraction, for every whole-number pass mark. */
    public function testTheShownPercentageDecidesLikeTheExactResult(): void {
        foreach ([3, 7, 30, 65, 250] as $total) {
            for ($correct = 0; $correct <= $total; $correct++) {
                foreach ([50, 66, 75, 80, 100] as $mark) {
                    $this->assertSame($correct * 100 >= $mark * $total, ExamScore::percent($correct, $total) >= $mark, "$correct/$total at $mark");
                }
            }
        }
    }
}
