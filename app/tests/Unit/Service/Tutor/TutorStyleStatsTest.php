<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\TutorEvent;
use OCA\Learning\Service\Tutor\TutorStyleStats;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use PHPUnit\Framework\TestCase;

final class TutorStyleStatsTest extends TestCase {
    private function e(string $type, ?int $qid, array $payload): TutorEvent {
        $e = new TutorEvent();
        $e->setType($type);
        $e->setQuestionId($qid);
        $e->setPayloadJson(json_encode($payload));
        return $e;
    }

    /** @return array{0: TutorStyleStats, 1: FakeDbConnection} */
    private function stats(array $queued = []): array {
        $db = new FakeDbConnection($queued);
        return [new TutorStyleStats($db), $db];
    }

    /** A wrong answer on q1 (objective o1), then a styled explanation of it. */
    private function styledHistory(string $style = 'analogy'): array {
        return [
            $this->e('card_issued', 1, ['format' => 'awaiting_answer', 'new' => true, 'obj' => 'o1']),
            $this->e('answer_checked', 1, ['correct' => false]),
            $this->e('turn', 1, ['move' => 'explain_after_wrong', 'source' => 'model', 'style' => $style, 'style_src' => 'rotation', 'obj' => 'o1']),
        ];
    }

    public function testAStyledTurnFollowedByTheNextSameObjectiveAttemptIsOneIncrementAndAHitWhenCorrect(): void {
        [$stats, $db] = $this->stats();
        $history = array_merge($this->styledHistory(), [$this->e('card_issued', 2, ['format' => 'awaiting_answer', 'new' => false, 'obj' => 'o1'])]);
        $stats->attribute($history, 2, 'o1', true);
        self::assertCount(1, $db->ignoreConflictInserts);
        self::assertSame(['question_id' => 1, 'style' => 'analogy', 'attempts' => 0, 'hits' => 0], $db->ignoreConflictInserts[0]['values']);
        $update = array_values(array_filter($db->issuedBuilders, static fn($b) => $b->operation === 'update'))[0];
        self::assertSame('attempts + 1', $update->setCalls['attempts']);
        self::assertSame('hits + 1', $update->setCalls['hits']);
    }

    public function testAWrongAttemptCountsAnAttemptButNoHit(): void {
        [$stats, $db] = $this->stats();
        $stats->attribute($this->styledHistory('steps'), 2, 'o1', false);
        $update = array_values(array_filter($db->issuedBuilders, static fn($b) => $b->operation === 'update'))[0];
        self::assertSame('hits + 0', $update->setCalls['hits']);
        self::assertSame('steps', $db->ignoreConflictInserts[0]['values']['style']);
    }

    public function testASecondAttemptWithoutANewStyledTurnDoesNotIncrementAgain(): void {
        [$stats, $db] = $this->stats();
        $history = array_merge($this->styledHistory(), [
            $this->e('card_issued', 2, ['obj' => 'o1']),
            $this->e('answer_checked', 2, ['correct' => true]),
            $this->e('card_issued', 3, ['obj' => 'o1']),
        ]);
        $stats->attribute($history, 3, 'o1', true);
        self::assertSame([], $db->ignoreConflictInserts);
        self::assertSame([], $db->issuedBuilders);
    }

    public function testAnotherObjectiveCardInBetweenDoesNotConsumeTheStyledTurn(): void {
        [$stats, $db] = $this->stats();
        $history = array_merge($this->styledHistory(), [
            $this->e('card_issued', 5, ['obj' => 'other']),
            $this->e('answer_checked', 5, ['correct' => true]),
            $this->e('card_issued', 2, ['obj' => 'o1']),
        ]);
        $stats->attribute($history, 2, 'o1', true);
        self::assertCount(1, $db->ignoreConflictInserts);
        self::assertSame(1, $db->ignoreConflictInserts[0]['values']['question_id']);
    }

    public function testATurnOfAnotherObjectiveOrWithoutStyleIsNotAttributed(): void {
        [$stats, $db] = $this->stats();
        $history = [
            $this->e('card_issued', 1, ['obj' => 'o9']),
            $this->e('answer_checked', 1, ['correct' => false]),
            $this->e('turn', 1, ['move' => 'explain_after_wrong', 'source' => 'model', 'style' => 'steps', 'style_src' => 'rotation', 'obj' => 'o9']),
            $this->e('turn', 1, ['move' => 'elaborate', 'source' => 'template']),
        ];
        $stats->attribute($history, 2, 'o1', true);
        self::assertSame([], $db->ignoreConflictInserts);
    }

    public function testNoHistoryAndUnknownStylesAreIgnored(): void {
        [$stats, $db] = $this->stats();
        $stats->attribute([], 2, 'o1', true);
        $stats->attribute([$this->e('turn', 1, ['style' => 'poetry', 'obj' => 'o1'])], 2, 'o1', true);
        self::assertSame([], $db->ignoreConflictInserts);
    }

    public function testObjectiveOfReadsTheIssuedCard(): void {
        self::assertSame('o1', TutorStyleStats::objectiveOf($this->styledHistory(), 1));
        self::assertNull(TutorStyleStats::objectiveOf($this->styledHistory(), 99));
    }

    public function testBestStyleIsNullWithFewerThanTwoStylesAtFiveAttempts(): void {
        self::assertNull(TutorStyleStats::pick([]));
        self::assertNull(TutorStyleStats::pick([['style' => 'analogy', 'attempts' => 50, 'hits' => 50]]));
        self::assertNull(TutorStyleStats::pick([
            ['style' => 'analogy', 'attempts' => 50, 'hits' => 50], ['style' => 'steps', 'attempts' => 4, 'hits' => 4]]));
    }

    public function testBestStyleNeedsFifteenAttemptsInTotal(): void {
        self::assertNull(TutorStyleStats::pick([
            ['style' => 'analogy', 'attempts' => 7, 'hits' => 7], ['style' => 'steps', 'attempts' => 7, 'hits' => 0]]));
        self::assertSame('analogy', TutorStyleStats::pick([
            ['style' => 'analogy', 'attempts' => 8, 'hits' => 8], ['style' => 'steps', 'attempts' => 7, 'hits' => 0]]));
    }

    public function testAStyledTurnOnTheCardBeingAnsweredIsNotAttributed(): void {
        // recall card: styled turn while needs_review, then the self-assessment of the SAME card
        [$stats, $db] = $this->stats();
        $stats->attribute($this->styledHistory(), 1, 'o1', true);
        self::assertSame([], $db->ignoreConflictInserts);
    }

    public function testBestStyleUsesTheSmoothedRate(): void {
        // 5/5 (6/7 = .857) beats 40/50 (41/52 = .788): the small sample is not trusted blindly
        self::assertSame('steps', TutorStyleStats::pick([
            ['style' => 'analogy', 'attempts' => '50', 'hits' => '40'], ['style' => 'steps', 'attempts' => '5', 'hits' => '5']]));
        self::assertSame('analogy', TutorStyleStats::pick([
            ['style' => 'analogy', 'attempts' => 20, 'hits' => 19], ['style' => 'example', 'attempts' => 20, 'hits' => 10]]));
    }

    public function testBestStyleTieOrderIsAnalogyExampleSteps(): void {
        $row = static fn(string $style): array => ['style' => $style, 'attempts' => 10, 'hits' => 5];
        self::assertSame('analogy', TutorStyleStats::pick([$row('steps'), $row('example'), $row('analogy')]));
        self::assertSame('example', TutorStyleStats::pick([$row('steps'), $row('example')]));
    }

    public function testBestStyleReadsOneQuestionWithTheMinimumGroup(): void {
        [$stats, $db] = $this->stats([new FakeQueryBuilder(FakeResult::fromFetchAll([
            ['style' => 'analogy', 'attempts' => '10', 'hits' => '2'], ['style' => 'example', 'attempts' => '10', 'hits' => '9'],
        ]))]);
        self::assertSame('example', $stats->bestStyle(42));
        $b = $db->issuedBuilders[0];
        self::assertSame('learning_q_style_stats', $b->from['table']);
        self::assertContains(['type' => 'eq', 'left' => 'question_id', 'right' => ['value' => 42, 'type' => \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT]], $b->whereCalls);
        self::assertContains(['type' => 'gte', 'left' => 'attempts', 'right' => ['value' => TutorStyleStats::MIN_ATTEMPTS, 'type' => \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT]], $b->andWhereCalls);
    }
}
