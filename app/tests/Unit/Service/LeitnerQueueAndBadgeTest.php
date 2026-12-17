<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\FsrsService;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\RichFeedbackService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeCacheFactory;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Remediation queue limit (audit #77) and the trouble_fixer badge notification (audit #76).
 */
#[AllowMockObjectsWithoutExpectations]
final class LeitnerQueueAndBadgeTest extends TestCase {

    private function service(FakeDbConnection $db, ?BadgeService $badges = null, ?TranslationService $translation = null, ?RichFeedbackService $rich = null): LeitnerService {
        $streakService = $this->createMock(StreakService::class);
        $streakService->method('getStreak')->willReturn(['current_streak' => 0]);
        $xpService = $this->createMock(XpService::class);
        $xpService->method('calculateXp')->willReturn(['level' => 1]);
        $xpService->method('applyMultiplier')->willReturnArgument(0);
        $translationService = $translation;
        if ($translationService === null) {
            $translationService = $this->createMock(TranslationService::class);
            $translationService->method('translateQuestions')->willReturnCallback(static fn(array $items): array => $items);
        }
        $translationService->method('normalizeLang')->willReturn(null);
        $translationService->method('translateAnswerRows')->willReturnCallback(static fn(array $rows): array => $rows);
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturn('');

        return new LeitnerService(
            $db,
            $this->createMock(PoolMapper::class),
            $this->createMock(PoolShareMapper::class),
            $badges ?? $this->createMock(BadgeService::class),
            $streakService,
            $xpService,
            new FakeCacheFactory(),
            $translationService,
            $config,
            $this->createMock(CourseService::class),
            $this->createMock(LernprofilService::class),
            new FsrsService(),
            $rich
        );
    }

    public function testRemediationLimitAppliesAfterTheAccuracyFilter(): void {
        $rows = [];
        // 20 items with many errors but ≥30 % accuracy come first (ORDER BY incorrect_count DESC) …
        for ($i = 1; $i <= 20; $i++) {
            $rows[] = ['id' => $i, 'question_id' => 100 + $i, 'pool_id' => 1, 'correct_count' => 8, 'incorrect_count' => 10,
                'question_type' => 'single', 'pbq_config' => null];
        }
        // … then 5 items at 0 %: these are the trouble spots
        for ($i = 21; $i <= 25; $i++) {
            $rows[] = ['id' => $i, 'question_id' => 100 + $i, 'pool_id' => 1, 'correct_count' => 0, 'incorrect_count' => 3,
                'question_type' => 'single', 'pbq_config' => null];
        }
        $itemsBuilder = new FakeQueryBuilder(FakeResult::fromFetchAll($rows));
        $db = new FakeDbConnection([$itemsBuilder, new FakeQueryBuilder(FakeResult::fromFetchAll([]))]);

        $items = $this->service($db)->getRemediationQueue('alice', 3);

        $this->assertNull($itemsBuilder->maxResults, 'a SQL LIMIT before the PHP filter cuts the trouble spots off');
        $this->assertSame([21, 22, 23], array_column($items, 'id'));
    }

    public function testTroubleFixerBadgeIsNotifiedOnce(): void {
        $badge = ['id' => 'trouble_fixer', 'name' => 'Trouble Fixer'];
        $badges = $this->createMock(BadgeService::class);
        $badges->expects($this->once())->method('checkAndAward')
            ->with('alice', 'trouble_fix', [], false)
            ->willReturn([$badge]);
        $badges->expects($this->once())->method('dispatchNotifications')->with('alice', [$badge]);

        $db = new FakeDbConnection([
            // item in box 1
            new FakeQueryBuilder(FakeResult::fromFetch([
                'id' => 77, 'question_id' => 10, 'pool_id' => 5, 'user_id' => 'alice', 'box' => 1,
                'next_review' => 0, 'correct_count' => 0, 'incorrect_count' => 1, 'last_rating' => null,
                'stability' => null, 'difficulty' => null, 'last_reviewed' => null,
            ])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)), // active exam check before grading
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'single'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 3]])), // the correct options
            new FakeQueryBuilder(null, 1), // CAS update of the item
            new FakeQueryBuilder(FakeResult::fromFetch(['cnt' => 1])), // cards today
            new FakeQueryBuilder(FakeResult::fromFetch(['daily_goal' => 20])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)), // active exam check
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 3, 'text' => 'A']])),
        ]);

        $response = $this->service($db, $badges)->answerQuestion(77, 3, 'alice');

        $this->assertTrue($response['correct']);
        $this->assertSame([$badge], $response['newly_earned_badges']);
    }

    /** @return list<array<string, mixed>> one due item of pool 1 (exam running) and one of pool 2 (no exam) */
    private function rowsOfAnExamPoolAndAFreePool(): array {
        $pbq = json_encode(['items' => [['label' => 'A', 'correct' => 'X']], 'expected' => 'secret']);
        return [
            ['id' => 1, 'question_id' => 10, 'pool_id' => 1, 'correct_count' => 0, 'incorrect_count' => 3, 'box' => 1, 'next_review' => 0,
                'question_type' => 'pbq', 'pbq_config' => $pbq, 'hint' => 'Exam pool hint', 'explanation' => 'Exam pool explanation',
                'stability' => null, 'difficulty' => null, 'last_reviewed' => null],
            ['id' => 2, 'question_id' => 20, 'pool_id' => 2, 'correct_count' => 0, 'incorrect_count' => 3, 'box' => 1, 'next_review' => 0,
                'question_type' => 'pbq', 'pbq_config' => $pbq, 'hint' => 'Free pool hint', 'explanation' => 'Free pool explanation',
                'stability' => null, 'difficulty' => null, 'last_reviewed' => null],
        ];
    }

    /** @param array<int, array<string, mixed>> $items keyed by item id */
    private function assertOnlyTheFreePoolIsServed(array $items): void {
        $this->assertSame([2], array_keys($items), 'a card of the exam pool takes no answer, so the queue leaves it out');
        $this->assertSame('Free pool hint', $items[2]['hint']);
        $this->assertSame('Free pool explanation', $items[2]['explanation']);
        $this->assertSame('secret', $items[2]['pbq_config']['expected']);
    }

    /** @return list<FakeQueryBuilder> the due items, then the exam check per pool, then the answers */
    private function queueQueries(): array {
        return [
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->rowsOfAnExamPoolAndAFreePool())),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 9, 'started_at' => time() - 60, 'time_limit_seconds' => 0])), // exam on pool 1
            new FakeQueryBuilder(FakeResult::fromFetch(false)), // none on pool 2
            new FakeQueryBuilder(FakeResult::fromFetchAll([])), // answers
        ];
    }

    /**
     * #66 + review: answerQuestion() refuses every card of a pool with a running counting exam, so
     * the Smart Queue leaves those cards out (before the limit) instead of serving cards that only
     * fail. The cards of other pools stay as they are.
     */
    public function testTheSmartQueueLeavesOutTheCardsOfAPoolWithARunningExam(): void {
        $db = new FakeDbConnection($this->queueQueries());

        $this->assertOnlyTheFreePoolIsServed(array_column($this->service($db)->getSmartQueue('alice', 10), null, 'id'));
    }

    public function testTheSmartQueueFillsItsLimitFromTheOtherPools(): void {
        $db = new FakeDbConnection($this->queueQueries());

        $this->assertSame([2], array_column($this->service($db)->getSmartQueue('alice', 1), 'id'));
    }

    public function testTheRemediationQueueLeavesOutTheCardsOfAPoolWithARunningExam(): void {
        $db = new FakeDbConnection($this->queueQueries());

        $this->assertOnlyTheFreePoolIsServed(array_column($this->service($db)->getRemediationQueue('alice', 10), null, 'id'));
    }

    /** The counts match their queues: a card the queue leaves out is not counted. */
    public function testTheQueueCountsLeaveOutThePoolsWithARunningExam(): void {
        $exam = new FakeQueryBuilder(FakeResult::fromFetch(['id' => 9, 'started_at' => time() - 60, 'time_limit_seconds' => 0]));
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([['pool_id' => 1, 'cnt' => 4], ['pool_id' => 2, 'cnt' => 3]])),
            $exam,
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);
        $this->assertSame(3, $this->service($db)->getQueueCount('alice'));

        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll(array_map(
                static fn(array $row): array => ['pool_id' => $row['pool_id'], 'correct_count' => 0, 'incorrect_count' => 3],
                $this->rowsOfAnExamPoolAndAFreePool()
            ))),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 9, 'started_at' => time() - 60, 'time_limit_seconds' => 0])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);
        $this->assertSame(1, $this->service($db)->getRemediationCount('alice'));
    }

    /** @return list<FakeQueryBuilder> a correct single-choice Leitner answer up to the reveal */
    private function answerQueries(bool $examRunsOnPool): array {
        return [
            new FakeQueryBuilder(FakeResult::fromFetch([
                'id' => 77, 'question_id' => 10, 'pool_id' => 5, 'user_id' => 'alice', 'box' => 2,
                'next_review' => 0, 'correct_count' => 1, 'incorrect_count' => 1, 'last_rating' => null,
                'stability' => null, 'difficulty' => null, 'last_reviewed' => null,
            ])),
            // active exam check before grading
            new FakeQueryBuilder(FakeResult::fromFetch($examRunsOnPool ? ['id' => 9, 'started_at' => time() - 60, 'time_limit_seconds' => 0] : false)),
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'single'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 3]])), // the correct options
            new FakeQueryBuilder(null, 1), // CAS update of the item
            new FakeQueryBuilder(FakeResult::fromFetch(['cnt' => 1])), // cards today
            new FakeQueryBuilder(FakeResult::fromFetch(['daily_goal' => 20])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)), // active exam check before the reveal
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 3, 'text' => 'A']])),
        ];
    }

    /** GitHub #66: Leitner and the Smart Queue answer through here; the reveal carries the feedback. */
    public function testTheLeitnerAnswerCarriesTheRichFeedback(): void {
        $payload = ['option_feedback' => [], 'background_fact' => 'B', 'key_takeaway' => null];
        $rich = $this->createMock(RichFeedbackService::class);
        $rich->expects($this->once())->method('forQuestion')->with(10)->willReturn($payload);

        $response = $this->service(new FakeDbConnection($this->answerQueries(false)), null, null, $rich)->answerQuestion(77, 3, 'alice');

        $this->assertSame($payload, $response['rich_feedback']);
    }

    public function testNoRichFeedbackWhileACountingExamRunsOnThePool(): void {
        $rich = $this->createMock(RichFeedbackService::class);
        $rich->expects($this->never())->method('forQuestion');

        // Since the exam check moved before the grading, the answer is refused outright.
        $this->expectException(\OCA\Learning\Service\ForbiddenException::class);
        $this->service(new FakeDbConnection($this->answerQueries(true)), null, null, $rich)->answerQuestion(77, 3, 'alice');
    }

    /**
     * Pre-existing (found with audit #229): the open-question model answer was blanked before the
     * translation, and translateQuestions() wrote the translated model answer back.
     */
    public function testTranslatedModelAnswerOfAnOpenQuestionStaysHidden(): void {
        $translation = $this->createMock(TranslationService::class);
        $translation->method('translateQuestions')->willReturnCallback(static function (array $items): array {
            foreach ($items as &$item) {
                foreach ($item['answers'] ?? [] as $i => $answer) {
                    $item['answers'][$i]['text'] = 'translated model answer';
                }
            }
            return $items;
        });
        $rows = [['id' => 1, 'question_id' => 10, 'pool_id' => 1, 'correct_count' => 0, 'incorrect_count' => 3,
            'question_type' => 'open', 'pbq_config' => null]];
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll($rows)),
            new FakeQueryBuilder(FakeResult::fromFetch(false)), // no exam on pool 1
            new FakeQueryBuilder(FakeResult::fromFetchAll([
                ['id' => 90, 'question_id' => 10, 'text' => 'model answer', 'is_correct' => 1, 'position' => 0],
            ])),
        ]);

        $items = $this->service($db, null, $translation)->getRemediationQueue('alice', 5);

        $this->assertSame('', $items[0]['answers'][0]['text']);
    }
}
