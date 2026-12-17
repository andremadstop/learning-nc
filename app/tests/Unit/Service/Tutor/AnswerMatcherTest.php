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
        self::assertNull($matcher->match('reset the passwrod', $this->options(), false), 'a typo is not graded');
        self::assertSame([12], $matcher->match('Reset the password', $this->options(), true));
        self::assertSame([7], $matcher->match('ÜBERPRÜFE DIE GERÄTE!', [
            ['id' => 7, 'text' => 'Überprüfe die Geräte.'],
        ], false));
    }

    public function testTheExactTextOfOneOfTwoSimilarOptionsIsThatOption(): void {
        $matcher = new AnswerMatcher();
        $options = [
            ['id' => 8, 'text' => 'Reset the password'],
            ['id' => 9, 'text' => 'Reset the passwords'],
        ];
        self::assertSame([8], $matcher->match('reset the password', $options, false));
        self::assertSame([9], $matcher->match('reset the passwords', $options, true));
        self::assertSame([8], $matcher->match('A', $options, false));
    }

    public static function nearMatchesThatMeanAnotherOption(): array {
        return [
            'port number' => ['TCP port 445', 'TCP port 443'],
            'enable vs disable' => ['enable the guest account', 'Disable the guest account'],
            'encrypt vs decrypt' => ['encrypt the backup', 'Decrypt the backup'],
            'inserted negation' => ['not rotate the credentials of the service account', 'Rotate the credentials of the service account'],
            'german prefix' => ['Verschlüsselung deaktivieren', 'Verschlüsselung aktivieren'],
            'german negation' => ['keine Firewall-Regel anlegen', 'Eine Firewall-Regel anlegen'],
            'a- prefix' => ['asymmetric encryption', 'Symmetric encryption'],
            'standard suffix' => ['802.11ax', '802.11ac'],
            'one swapped protocol' => ['use udp for reliable delivery', 'Use TCP for reliable delivery'],
            'direction' => ['block all outbound traffic on port 22', 'Block all inbound traffic on port 22'],
            'typo' => ['disabel the guest account', 'Disable the guest account'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nearMatchesThatMeanAnotherOption')]
    public function testFreeTextThatIsNotExactlyAnOptionIsNotGraded(string $input, string $option): void {
        $matcher = new AnswerMatcher();
        // Before 2026-12-17 a near match (>= 85 % similar) was graded as this option.
        $options = [['id' => 1, 'text' => $option], ['id' => 2, 'text' => 'Something entirely different here']];
        self::assertNull($matcher->match($input, $options, false), $input);
        self::assertSame([1], $matcher->match($option, $options, false), 'the exact text still matches');
    }
}
