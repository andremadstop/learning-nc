<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\Tutor\MasteryCalculator;
use PHPUnit\Framework\TestCase;

final class MasteryCalculatorTest extends TestCase {
    public function testLaplaceAccuracyAndMeanRetrievabilityHaveEqualWeight(): void {
        $result = (new MasteryCalculator())->forObjective(3, 1, [0.9, 0.3]);

        self::assertEqualsWithDelta(19 / 30, $result['value'], 0.0000001);
        self::assertTrue($result['known']);
        self::assertSame(2, $result['n']);
    }

    public function testKnowledgeDependsOnAnswersRatherThanNumberOfItems(): void {
        $calculator = new MasteryCalculator();
        foreach ([[0, 0, false], [1, 0, false], [1, 1, false], [3, 0, true], [0, 3, true]] as [$correct, $incorrect, $known]) {
            self::assertSame($known, $calculator->forObjective($correct, $incorrect, [0.9])['known']);
        }
        self::assertFalse($calculator->forObjective(2, 0, [0.9, 0.9, 0.9])['known']);
    }

    public function testEmptyObjectiveIsUnknownAndDoesNotDivideByZero(): void {
        self::assertSame(
            ['value' => 0.25, 'known' => false, 'n' => 0],
            (new MasteryCalculator())->forObjective(0, 0, []),
        );
    }

    public function testZeroRetrievabilityStillCountsAsAReviewedItem(): void {
        $result = (new MasteryCalculator())->forObjective(0, 3, [0.0, 0.0]);
        self::assertSame(0.1, $result['value']);
        self::assertTrue($result['known']);
        self::assertSame(2, $result['n']);
    }
}
