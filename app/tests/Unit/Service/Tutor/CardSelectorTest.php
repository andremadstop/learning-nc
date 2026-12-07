<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\Tutor\Candidate;
use OCA\Learning\Service\Tutor\CardSelector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CardSelectorTest extends TestCase {
    private CardSelector $selector;

    protected function setUp(): void {
        $this->selector = new CardSelector();
    }

    private static function cand(int $qid, string $obj = 'o1', ?int $itemId = 1, bool $due = false, ?float $r = 0.9, int $box = 3, string $type = 'single', array $concepts = [], int $len = 80, bool $listStyle = false): Candidate {
        return new Candidate($qid, 7, $itemId, $type, $itemId === null ? null : $r, $due, $box, $obj, $concepts, $len, $listStyle);
    }

    private static function state(array $over = []): array {
        return $over + ['recent' => [], 'newInSession' => 0, 'cardsDone' => 0, 'mode' => 'walk', 'focus' => null, 'requeue' => []];
    }

    private static function rated(int $qid, string $obj, bool $correct = true, bool $new = false): array {
        return ['qid' => $qid, 'obj' => $obj, 'correct' => $correct, 'sure' => true, 'new' => $new];
    }

    public function testDueCardBeatsNewCard(): void {
        $pick = $this->selector->pick([self::cand(1, itemId: null), self::cand(2, due: true, r: 0.2)], self::state(), [], [], 1);
        $this->assertSame(2, $pick['questionId']);
    }

    public function testNeverAThirdCardOfTheSameObjectiveWhenAnAlternativeExists(): void {
        $s = self::state(['recent' => [self::rated(10, 'o1'), self::rated(11, 'o1')], 'cardsDone' => 2]);
        $pick = $this->selector->pick([self::cand(1, 'o1', due: true, r: 0.0), self::cand(2, 'o2')], $s, [], [], 1);
        $this->assertSame(2, $pick['questionId']);
        // Without an alternative the objective may repeat.
        $this->assertSame(1, $this->selector->pick([self::cand(1, 'o1')], $s, [], [], 1)['questionId']);
    }

    public function testFocusFavoursFocusObjectivesButEveryFourthCardLeavesThem(): void {
        $cands = [self::cand(1, 'f'), self::cand(2, 'x')];
        $this->assertSame(1, $this->selector->pick($cands, self::state(['focus' => 'f', 'cardsDone' => 0]), [], [], 1)['questionId']);
        $this->assertSame(2, $this->selector->pick($cands, self::state(['focus' => 'f', 'cardsDone' => 3]), [], [], 1)['questionId']);
    }

    public function testLowAccuracyRemovesTheNewBonusAndFavoursRetrievableCards(): void {
        $recent = [];
        for ($i = 0; $i < 6; $i++) {
            $recent[] = self::rated(100 + $i, 'z' . $i, $i === 0); // 1 of 6 correct
        }
        $s = self::state(['recent' => $recent, 'cardsDone' => 6]);
        $pick = $this->selector->pick([self::cand(1, 'a', itemId: null), self::cand(2, 'b', r: 0.8)], $s, [], [], 1);
        $this->assertSame(2, $pick['questionId']);
        // With the default accuracy (0.8) the new card wins.
        $this->assertSame(1, $this->selector->pick([self::cand(1, 'a', itemId: null), self::cand(2, 'b', r: 0.8)], self::state(), [], [], 1)['questionId']);
    }

    public function testAtMostFiveNewCardsPerSession(): void {
        $s = self::state(['newInSession' => 5]);
        $this->assertNull($this->selector->pick([self::cand(1, itemId: null)], $s, [], [], 1));
        $this->assertSame(2, $this->selector->pick([self::cand(1, itemId: null), self::cand(2)], $s, [], [], 1)['questionId']);
    }

    public function testNeverTwoNewCardsInARowWhenAnAlternativeExists(): void {
        $s = self::state(['recent' => [self::rated(9, 'q', true, true)], 'newInSession' => 1, 'cardsDone' => 1]);
        $pick = $this->selector->pick([self::cand(1, 'a', itemId: null), self::cand(2, 'b')], $s, [], [], 1);
        $this->assertSame(2, $pick['questionId']);
    }

    public function testRequeueReturnsOnlyAfterThreeOtherCardsAsRecall(): void {
        $cands = [self::cand(5, 'a', box: 4, r: 0.95), self::cand(6, 'b', due: true, r: 0.1)];
        $recent = [self::rated(5, 'a', false)];
        $early = self::state(['recent' => $recent, 'cardsDone' => 2, 'requeue' => [['qid' => 5, 'after' => 4]]]);
        $this->assertSame(6, $this->selector->pick($cands, $early, [], [], 1)['questionId']);
        $late = self::state(['recent' => $recent, 'cardsDone' => 4, 'requeue' => [['qid' => 5, 'after' => 4]]]);
        $this->assertSame(['questionId' => 5, 'format' => 'recall'], $this->selector->pick($cands, $late, [], [], 1));
    }

    public function testRatedCardsAndPbqAreNeverPicked(): void {
        $s = self::state(['recent' => [self::rated(1, 'a')], 'cardsDone' => 1]);
        $this->assertNull($this->selector->pick([self::cand(1), self::cand(2, type: 'pbq')], $s, [], [], 1));
    }

    public function testModes(): void {
        $mastery = ['a' => ['value' => 0.2, 'known' => true], 'b' => ['value' => 0.5, 'known' => true], 'c' => ['value' => 0.9, 'known' => true]];
        $cands = [self::cand(1, 'a'), self::cand(2, 'b'), self::cand(3, 'c', due: true, r: 0.1), self::cand(4, 'd', concepts: ['vlan'])];
        $this->assertSame(3, $this->selector->pick($cands, self::state(['mode' => 'due']), $mastery, [], 1)['questionId']);
        $weak = $this->selector->pick($cands, self::state(['mode' => 'weak']), $mastery, [], 1)['questionId'];
        $this->assertContains($weak, [1, 2]);
        $this->assertSame(4, $this->selector->pick($cands, self::state(['mode' => 'topic', 'focus' => 'vlan']), $mastery, [], 1)['questionId']);
        $this->assertNull($this->selector->pick($cands, self::state(['mode' => 'topic', 'focus' => 'nope']), $mastery, [], 1));
        // due mode without due cards falls back to weak
        $noDue = [self::cand(1, 'a'), self::cand(3, 'c')];
        $this->assertSame(1, $this->selector->pick($noDue, self::state(['mode' => 'due']), $mastery, [], 1)['questionId']);
    }

    public function testOpenMisconceptionRaisesTheCard(): void {
        $cands = [self::cand(1, 'a'), self::cand(2, 'b', concepts: ['subnetting'])];
        $this->assertSame(2, $this->selector->pick($cands, self::state(), [], ['subnetting' => 1.0], 1)['questionId']);
    }

    public function testEmptyCandidatesGiveNull(): void {
        $this->assertNull($this->selector->pick([], self::state(), [], [], 1));
    }

    public function testJitterIsDeterministicAndBounded(): void {
        $this->assertSame(CardSelector::jitter(3, 9), CardSelector::jitter(3, 9));
        $this->assertGreaterThanOrEqual(0.0, CardSelector::jitter(3, 9));
        $this->assertLessThan(1.0, CardSelector::jitter(3, 9));
    }

    public static function formats(): iterable {
        yield 'open' => [self::cand(1, type: 'open'), false, 'open_input'];
        yield 'new single' => [self::cand(1, itemId: null), false, 'recall'];
        yield 'low R multi' => [self::cand(1, r: 0.5, type: 'multi'), false, 'recall'];
        yield 'low box' => [self::cand(1, box: 2), false, 'recall'];
        yield 'misconception' => [self::cand(1), true, 'recall'];
        yield 'well known' => [self::cand(1), false, 'awaiting_answer'];
        yield 'which of the following' => [self::cand(1, itemId: null, listStyle: true), false, 'awaiting_answer'];
        yield 'too short' => [self::cand(1, itemId: null, len: 39), false, 'awaiting_answer'];
    }

    #[DataProvider('formats')]
    public function testFormat(Candidate $c, bool $misc, string $expected): void {
        $this->assertSame($expected, $this->selector->format($c, $misc));
    }

    public function testNeedsOptionsHeuristic(): void {
        $this->assertTrue(CardSelector::needsOptions('Which of the following ports is used by SSH?'));
        $this->assertTrue(CardSelector::needsOptions('All of the above'));
        $this->assertFalse(CardSelector::needsOptions('A user reports that the VPN drops every hour. What is the cause?'));
    }
}
