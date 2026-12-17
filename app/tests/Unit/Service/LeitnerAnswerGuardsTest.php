<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Pool;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\FsrsService;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeCacheFactory;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Leitner answers and queues: no grading while a counting exam runs on the pool, exact grading of
 * multiple-choice questions, only pools the user can still reach, and the required-pool lock
 * without a course id.
 */
#[AllowMockObjectsWithoutExpectations]
final class LeitnerAnswerGuardsTest extends TestCase {
    /** @param list<int> $reachablePools pools the user owns; every other pool is reachable only through a course */
    private function service(FakeDbConnection $db, array $reachablePools = [5], ?CourseService $courseService = null): LeitnerService {
        $streak = $this->createMock(StreakService::class);
        $streak->method('getStreak')->willReturn(['current_streak' => 0]);
        $xp = $this->createMock(XpService::class);
        $xp->method('calculateXp')->willReturn(['level' => 1]);
        $xp->method('applyMultiplier')->willReturnArgument(0);
        $translation = $this->createMock(TranslationService::class);
        $translation->method('normalizeLang')->willReturn(null);
        $translation->method('translateQuestions')->willReturnCallback(static fn(array $items): array => $items);
        $translation->method('translateAnswerRows')->willReturnCallback(static fn(array $rows): array => $rows);
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturn('');
        $pools = $this->createMock(PoolMapper::class);
        $pools->method('find')->willReturnCallback(static function (int $poolId) use ($reachablePools): Pool {
            if (in_array($poolId, $reachablePools, true)) {
                return new Pool();
            }
            throw new DoesNotExistException('not the owner');
        });
        $shares = $this->createMock(PoolShareMapper::class);
        $shares->method('findByPoolAndUser')->willReturn(null);

        return new LeitnerService(
            $db,
            $pools,
            $shares,
            $this->createMock(BadgeService::class),
            $streak,
            $xp,
            new FakeCacheFactory(),
            $translation,
            $config,
            $courseService ?? $this->createMock(CourseService::class),
            $this->createMock(LernprofilService::class),
            new FsrsService()
        );
    }

    /** @return array<string, mixed> */
    private function item(int $poolId = 5): array {
        return [
            'id' => 77, 'question_id' => 10, 'pool_id' => $poolId, 'user_id' => 'alice', 'box' => 2,
            'next_review' => 0, 'correct_count' => 1, 'incorrect_count' => 1, 'last_rating' => null,
            'stability' => null, 'difficulty' => null, 'last_reviewed' => null,
        ];
    }

    /**
     * A preview answer during a counting exam on the same pool is refused before it is graded.
     * Before, only the reveal of the correct ids was withheld and `correct` still answered yes/no,
     * without any write, as often as asked.
     */
    public function testAPreviewAnswerIsRefusedWhileACountingExamRunsOnThePool(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->item())),
            // running counting exam on pool 5 (read as the question type by a grader that does not check first)
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 9, 'started_at' => time() - 60, 'time_limit_seconds' => 0])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 9, 'started_at' => time() - 60, 'time_limit_seconds' => 0])),
        ]);

        $this->expectException(ForbiddenException::class);
        $this->service($db)->answerQuestion(77, 3, 'alice', null, null, null, null, true);
    }

    /**
     * One correct option of a multiple-choice question, sent as a single answerId, is not a full
     * answer: the chosen set must equal the set of correct options.
     */
    public function testASingleAnswerIdOnAMultipleChoiceQuestionIsNotCorrect(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->item())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),                                             // no running exam
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'multi', 'is_correct' => true])), // question type
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),                            // the chosen option is one of the correct ones
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'A'], ['id' => 12, 'text' => 'B']])), // all correct options
        ]);

        $response = $this->service($db)->answerQuestion(77, 11, 'alice', null, null, null, null, true);

        $this->assertFalse($response['correct'], 'one of two correct options must not count as the full answer');
    }

    public function testTheOnlyCorrectOptionOfASingleChoiceQuestionIsStillCorrect(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->item())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'single'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'A']])),
        ]);

        $response = $this->service($db)->answerQuestion(77, 11, 'alice', null, null, null, null, true);

        $this->assertTrue($response['correct']);
    }

    /**
     * Access to the pool was withdrawn (course membership or share removed): the card left behind
     * takes no answer, so it is no yes/no oracle on the pool any more.
     */
    public function testACardOfAPoolTheUserCanNoLongerReachTakesNoAnswer(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->item())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),                  // no course gives access any more
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),
        ]);

        $this->expectExceptionMessage('Item not found');
        $this->service($db, [])->answerQuestion(77, 3, 'alice', null, null, null, null, true);
    }

    /** @return list<array<string, mixed>> one due card of pool 5 (access withdrawn) and one of pool 6 (owned) */
    private function cardsOfARevokedAndAnOwnedPool(): array {
        return [
            ['id' => 1, 'question_id' => 10, 'pool_id' => 5, 'correct_count' => 0, 'incorrect_count' => 3, 'box' => 1, 'next_review' => 0,
                'question_type' => 'single', 'pbq_config' => null, 'stability' => null, 'difficulty' => null, 'last_reviewed' => null],
            ['id' => 2, 'question_id' => 20, 'pool_id' => 6, 'correct_count' => 0, 'incorrect_count' => 3, 'box' => 1, 'next_review' => 0,
                'question_type' => 'single', 'pbq_config' => null, 'stability' => null, 'difficulty' => null, 'last_reviewed' => null],
        ];
    }

    public function testTheSmartQueueLeavesOutPoolsTheUserCanNoLongerReach(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->cardsOfARevokedAndAnOwnedPool())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)), // pool 5: no course gives access
        ]);

        $items = $this->service($db, [6])->getSmartQueue('alice', 10);

        $this->assertSame([2], array_column($items, 'id'));
    }

    public function testTheRemediationQueueLeavesOutPoolsTheUserCanNoLongerReach(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->cardsOfARevokedAndAnOwnedPool())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $items = $this->service($db, [6])->getRemediationQueue('alice', 10);

        $this->assertSame([2], array_column($items, 'id'));
    }

    public function testTheQueueCountLeavesOutPoolsTheUserCanNoLongerReach(): void {
        // fetch() answers a plain COUNT(*) over all cards; fetchAll() the count per pool
        $db = new FakeDbConnection([
            new FakeQueryBuilder(new FakeResult([['cnt' => 5]], [['pool_id' => 5, 'cnt' => 2], ['pool_id' => 6, 'cnt' => 3]])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $this->assertSame(3, $this->service($db, [6])->getQueueCount('alice'));
    }

    public function testTheRemediationCountLeavesOutPoolsTheUserCanNoLongerReach(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(new FakeResult([
                ['pool_id' => 5, 'correct_count' => 0, 'incorrect_count' => 3],
                ['pool_id' => 6, 'correct_count' => 0, 'incorrect_count' => 3],
            ])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $this->assertSame(1, $this->service($db, [6])->getRemediationCount('alice'));
    }

    /**
     * Without a course id the required-pool lock of the user's courses still applies when the pool
     * is reachable only through them.
     */
    public function testTheDueQueueWithoutCourseIdKeepsTheRequiredPoolLock(): void {
        $courses = $this->createMock(CourseService::class);
        $courses->method('isPoolLockedByRequiredPools')->with(42, 'alice')->willReturn(true);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])), // course access
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
        ]);

        $this->expectExceptionMessage('Required pools must be completed first');
        $this->service($db, [], $courses)->getDueQuestions(42, 'alice', 10);
    }

    public function testInitializingWithoutCourseIdKeepsTheRequiredPoolLock(): void {
        $courses = $this->createMock(CourseService::class);
        $courses->method('isPoolLockedByRequiredPools')->with(42, 'alice')->willReturn(true);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 10]])),
        ]);

        $this->expectExceptionMessage('Required pools must be completed first');
        $this->service($db, [], $courses)->initializePool(42, 'alice');
    }

    /** The owner is never asked about course locks. */
    public function testTheOwnerIsNotAskedAboutTheRequiredPoolLock(): void {
        $courses = $this->createMock(CourseService::class);
        $courses->expects($this->never())->method('isPoolLockedByRequiredPools');
        $db = new FakeDbConnection([new FakeQueryBuilder(FakeResult::fromFetchAll([]))]);

        $this->assertSame([], $this->service($db, [42], $courses)->getDueQuestions(42, 'alice', 10));
    }
    /** @return CourseService the required-pool lock holds for pool 5 only */
    private function requiredPoolLockOnPoolFive(): CourseService {
        $courses = $this->createMock(CourseService::class);
        $courses->method('isPoolLockedByRequiredPools')->willReturnCallback(static fn(int $poolId): bool => $poolId === 5);
        return $courses;
    }

    /**
     * Cards that exist from before stay behind when a required pool of the course becomes
     * outstanding (a pool was marked required, or a new required pool was added). The Smart Queue
     * leaves them out like the due queue of that pool: pool 5 is reachable only through the
     * course, pool 6 is owned.
     */
    public function testTheSmartQueueLeavesOutExistingCardsOfAPoolBehindOutstandingRequiredPools(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->cardsOfARevokedAndAnOwnedPool())),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])), // pool 5: course access
            new FakeQueryBuilder(FakeResult::fromFetch(false)),       // no running exam
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $items = $this->service($db, [6], $this->requiredPoolLockOnPoolFive())->getSmartQueue('alice', 10);

        $this->assertSame([2], array_column($items, 'id'));
    }

    public function testTheRemediationQueueLeavesOutExistingCardsOfAPoolBehindOutstandingRequiredPools(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->cardsOfARevokedAndAnOwnedPool())),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $items = $this->service($db, [6], $this->requiredPoolLockOnPoolFive())->getRemediationQueue('alice', 10);

        $this->assertSame([2], array_column($items, 'id'));
    }

    public function testTheQueueCountLeavesOutExistingCardsOfAPoolBehindOutstandingRequiredPools(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(new FakeResult([['cnt' => 5]], [['pool_id' => 5, 'cnt' => 2], ['pool_id' => 6, 'cnt' => 3]])),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $this->assertSame(3, $this->service($db, [6], $this->requiredPoolLockOnPoolFive())->getQueueCount('alice'));
    }

    public function testTheRemediationCountLeavesOutExistingCardsOfAPoolBehindOutstandingRequiredPools(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(new FakeResult([
                ['pool_id' => 5, 'correct_count' => 0, 'incorrect_count' => 3],
                ['pool_id' => 6, 'correct_count' => 0, 'incorrect_count' => 3],
            ])),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $this->assertSame(1, $this->service($db, [6], $this->requiredPoolLockOnPoolFive())->getRemediationCount('alice'));
    }

    /** An existing card of a pool behind outstanding required pools takes no answer, a preview included. */
    public function testAnExistingCardOfAPoolBehindOutstandingRequiredPoolsTakesNoAnswer(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->item())),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])),                    // course access
            new FakeQueryBuilder(FakeResult::fromFetch(false)),                          // no running exam
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'single'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'A']])),
        ]);

        $this->expectExceptionMessage('Required pools must be completed first');
        $this->service($db, [], $this->requiredPoolLockOnPoolFive())->answerQuestion(77, 11, 'alice', null, null, null, null, true);
    }

    /** The owner keeps the cards of an own pool that a course puts behind required pools. */
    public function testTheOwnerKeepsTheCardsOfAPoolBehindOutstandingRequiredPools(): void {
        $courses = $this->createMock(CourseService::class);
        $courses->expects($this->never())->method('isPoolLockedByRequiredPools');
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->cardsOfARevokedAndAnOwnedPool())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $items = $this->service($db, [5, 6], $courses)->getSmartQueue('alice', 10);

        $this->assertSame([1, 2], array_column($items, 'id'));
    }
}
