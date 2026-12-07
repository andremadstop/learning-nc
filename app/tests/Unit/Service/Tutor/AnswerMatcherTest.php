<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\Tutor\AnswerMatcher;
use PHPUnit\Framework\TestCase;

final class AnswerMatcherTest extends TestCase {
    /** @return list<array{id:int,text:string}> */
    private function options(): array {
        return [
            ['id' => 91, 'text' => 'Isolate the affected host'],
            ['id' => 12, 'text' => 'Reset the password'],
            ['id' => 57, 'text' => 'Collect forensic evidence'],
        ];
    }

    public function testLettersReferToDisplayedOrder(): void {
        $matcher = new AnswerMatcher();
        foreach (['B', 'b.', 'Antwort B', 'answer b', 'option B', '  b  '] as $input) {
            self::assertSame([12], $matcher->match($input, $this->options(), false), $input);
        }
        self::assertSame([57], $matcher->match('A', array_reverse($this->options()), false));
    }

    public function testMultiLettersAreUniqueAndReturnedInDisplayedOrder(): void {
        $matcher = new AnswerMatcher();
        foreach (['A und C', 'A, C', 'A and C', 'C, A', 'A, A, C', 'answer A and option C'] as $input) {
            self::assertSame([91, 57], $matcher->match($input, $this->options(), true), $input);
        }
        self::assertSame([12], $matcher->match('B', $this->options(), true));
    }

    public function testUnclearOrInvalidLettersDoNotGuessAnAnswer(): void {
        $matcher = new AnswerMatcher();
        foreach (['bravo', 'ich weiß nicht', '', '...', 'D', 'A, Z', 'A B', 'A or C', 'B, sicher', '12', 'A,'] as $input) {
            self::assertNull($matcher->match($input, $this->options(), true), $input);
        }
        foreach (['A und C', 'A, C', 'A and C'] as $input) {
            self::assertNull($matcher->match($input, $this->options(), false), $input);
        }
        self::assertNull($matcher->match('A', [], false));
    }

    public function testOptionTextIgnoresCasePunctuationAndWhitespace(): void {
        $matcher = new AnswerMatcher();
        self::assertSame([12], $matcher->match('RESET   THE PASSWORD!', $this->options(), false));
        self::assertSame([12], $matcher->match('reset the passwrod', $this->options(), false));
        self::assertSame([12], $matcher->match('Reset the password', $this->options(), true));
        self::assertSame([7], $matcher->match('ÜBERPRÜFE DIE GERÄTE!', [
            ['id' => 7, 'text' => 'Überprüfe die Geräte.'],
        ], false));
    }

    public function testSimilarityThresholdIncludesExactlyEightyFivePercent(): void {
        $matcher = new AnswerMatcher();
        $options = [['id' => 7, 'text' => 'abcdefghijklmnopqrst']];
        self::assertSame([7], $matcher->match('abcdefghijklmnopqxyz', $options, false));
        self::assertNull($matcher->match('abcdefghijklmnopwxyz', $options, false));
    }

    public function testTwoSimilarOptionsAreAmbiguousEvenWithOneExactMatch(): void {
        $matcher = new AnswerMatcher();
        $options = [
            ['id' => 8, 'text' => 'Reset the password'],
            ['id' => 9, 'text' => 'Reset the passwords'],
        ];
        self::assertNull($matcher->match('reset the password', $options, false));
        self::assertNull($matcher->match('reset the password', $options, true));
        self::assertSame([8], $matcher->match('A', $options, false));
    }
}
