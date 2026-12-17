<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Pool;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseModeClosedException;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\FsrsService;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\RichFeedbackService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeCacheFactory;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** S6b: explicit self-assessment and per-question item creation for the tutor. */
#[AllowMockObjectsWithoutExpectations]
final class LeitnerTutorReviewTest extends TestCase {
    private PoolMapper&MockObject $pools;
    private PoolShareMapper&MockObject $shares;
    private CourseService&MockObject $courses;
    private QuestionService&MockObject $questions;
    private XpService&MockObject $xp;
    private BadgeService&MockObject $badges;
    private LernprofilService&MockObject $profile;
    private FakeCacheFactory $cache;

    protected function setUp(): void {
        $this->pools = $this->createMock(PoolMapper::class);
        $this->shares = $this->createMock(PoolShareMapper::class);
        $this->courses = $this->createMock(CourseService::class);
        $this->questions = $this->createMock(QuestionService::class);
        $this->xp = $this->createMock(XpService::class);
        $this->xp->method('calculateXp')->willReturn(['level' => 2]);
        $this->xp->method('applyMultiplier')->willReturnArgument(0);
        $this->badges = $this->createMock(BadgeService::class);
        $this->profile = $this->createMock(LernprofilService::class);
        $this->cache = new FakeCacheFactory();
    }

    public function testSelfAssessmentOverridesFailedOpenPreviewWithoutScoringAgain(): void {
        $this->pools->method('find')->willReturn(new Pool());
        $update = new FakeQueryBuilder(null, 1);
        $db = new FakeDbConnection([
            $this->row($this->item()), $this->row(false), $this->row(['question_type' => 'open']),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['text' => 'firewall']])),
            $this->row(false),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['text' => 'firewall']])),
            $this->row($this->item()), $this->row(false), $update,
            $this->row(['cnt' => 1]), $this->row(['daily_goal' => 20]),
        ]);
        $this->xp->expects($this->once())->method('incrementLeitnerXp')->with('alice', 2, true);
        $this->xp->expects($this->once())->method('syncLevel')->with('alice');
        $this->profile->expects($this->once())->method('invalidateCache')->with('alice');
        $this->badges->expects($this->never())->method('checkAndAward');
        $service = $this->service($db);

        $preview = $service->answerQuestion(77, null, 'alice', answerText: 'banana', preview: true);
        $this->assertFalse($preview['correct']);
        $this->assertTrue($preview['awaiting_rating']);
        $this->assertSame(0, $db->beginTransactionCalls);
        $reviewStart = count($db->issuedBuilders);

        $response = $service->recordSelfRatedReview(77, 'alice', 2, 'de');

        $this->assertTrue($response['correct']);
        $this->assertSame(2, $response['rating']);
        $this->assertSame(2, $response['new_box']);
        $this->assertFalse($response['awaiting_rating']);
        $this->assertFalse($response['preview']);
        $this->assertSame(5, $update->setCalls['correct_count']['value']);
        $this->assertSame(2, $update->setCalls['incorrect_count']['value']);
        $this->assertSame(2, $update->setCalls['last_rating']['value']);
        $this->assertSame(1, $db->beginTransactionCalls);
        $this->assertSame(1, $db->commitCalls);
        $this->assertSame(0, $db->rollBackCalls);
        $this->assertSame(['user_state_alice'], $this->cache->cache->removedKeys);
        foreach (array_slice($db->issuedBuilders, $reviewStart) as $builder) {
            $this->assertNotContains($builder->from['table'] ?? '', ['learning_questions', 'learning_answers'],
                'Self-assessment must not read the question or score the answer again');
        }
        foreach (['correct_answer_text', 'user_answer_text', 'rich_feedback'] as $key) {
            $this->assertArrayNotHasKey($key, $response);
        }
        $this->assertSame(['id' => 77, 'user_id' => 'alice'], $this->conditions($db->issuedBuilders[$reviewStart]));
    }

    public static function ratings(): iterable {
        yield 'missed' => [1, false, 1, 0];
        yield 'partly' => [2, true, 2, 2];
        yield 'had it' => [3, true, 3, 5];
    }

    #[DataProvider('ratings')]
    public function testSelfAssessmentPersistsTheExplicitRating(int $rating, bool $correct, int $box, int $xp): void {
        $this->pools->method('find')->willReturn(new Pool());
        $update = new FakeQueryBuilder(null, 1);
        $db = new FakeDbConnection([
            $this->row($this->item()), $this->row(false), $update,
            $this->row(['cnt' => 1]), $this->row(['daily_goal' => 20]),
        ]);
        $this->xp->expects($correct ? $this->once() : $this->never())
            ->method('incrementLeitnerXp')->with('alice', $xp, true);
        $response = $this->service($db)->recordSelfRatedReview(77, 'alice', $rating);

        $this->assertSame($rating, $response['rating']);
        $this->assertSame($correct, $response['correct']);
        $this->assertSame($box, $response['new_box']);
        $this->assertSame($rating, $update->setCalls['last_rating']['value']);
        $this->assertSame(4 + (int)$correct, $update->setCalls['correct_count']['value']);
        $this->assertSame(2 + (int)!$correct, $update->setCalls['incorrect_count']['value']);
        $this->assertSame(1, $db->commitCalls);
    }

    public static function invalidRatings(): iterable {
        foreach ([-1, 0, 4, 5] as $rating) {
            yield (string)$rating => [$rating];
        }
    }

    #[DataProvider('invalidRatings')]
    public function testInvalidSelfRatingHasNoEffects(int $rating): void {
        $this->pools->method('find')->willReturn(new Pool());
        $db = new FakeDbConnection([$this->row($this->item()), $this->row(false)]);
        $this->expectNoReviewEffects();
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->service($db)->recordSelfRatedReview(77, 'alice', $rating);
        } finally {
            $this->assertReadOnly($db);
        }
    }

    public function testExamRejectsSelfAssessmentBeforeAnyWrite(): void {
        $this->pools->method('find')->willReturn(new Pool());
        $exam = $this->row(['id' => 9, 'started_at' => time(), 'time_limit_seconds' => 0]);
        $db = new FakeDbConnection([$this->row($this->item()), $exam]);
        $this->expectNoReviewEffects();
        $this->expectException(ForbiddenException::class);
        try {
            $this->service($db)->recordSelfRatedReview(77, 'alice', 2);
        } finally {
            $this->assertReadOnly($db);
            $this->assertSame(['pool_id' => 5, 'user_id' => 'alice', 'mode' => 'exam'], $this->conditions($exam));
            $this->assertContains(['type' => 'isNull', 'field' => 'exam_kind'], $exam->andWhereCalls);
            $this->assertContains(['type' => 'isNull', 'field' => 'completed_at'], $exam->andWhereCalls);
        }
    }

    public function testSelfAssessmentCannotLoadAnotherUsersItem(): void {
        $item = $this->row(false);
        $db = new FakeDbConnection([$item]);
        $this->expectNoReviewEffects();
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Item not found');
        try {
            $this->service($db)->recordSelfRatedReview(77, 'bob', 2);
        } finally {
            $this->assertReadOnly($db);
            $this->assertCount(1, $db->issuedBuilders);
            $this->assertSame(['id' => 77, 'user_id' => 'bob'], $this->conditions($item));
        }
    }

    public function testClosedCourseRejectsSelfAssessment(): void {
        $this->pools->method('find')->willThrowException(new DoesNotExistException('not owner'));
        $this->shares->method('findByPoolAndUser')->willReturn(null);
        $this->courses->expects($this->once())->method('isPoolModeClosedByCourses')
            ->with(5, 'alice', 'leitner', null)->willReturn(true);
        // Item, then the course-access lookup (reached through a course).
        $db = new FakeDbConnection([$this->row($this->item()), $this->row(['id' => 1])]);
        $this->expectNoReviewEffects();
        $this->expectException(CourseModeClosedException::class);
        try {
            $this->service($db)->recordSelfRatedReview(77, 'alice', 2);
        } finally {
            $this->assertReadOnly($db);
            $this->assertCount(2, $db->issuedBuilders);
        }
    }

    public function testSelfAssessmentOnAPoolNoLongerReachableIsItemNotFound(): void {
        // Membership or share withdrawn after the card was made: same guard as answerQuestion().
        $this->pools->method('find')->willThrowException(new DoesNotExistException('not owner'));
        $this->shares->method('findByPoolAndUser')->willReturn(null);
        $db = new FakeDbConnection([$this->row($this->item()), $this->row(false)]);
        $this->expectNoReviewEffects();
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Item not found');
        try {
            $this->service($db)->recordSelfRatedReview(77, 'alice', 2);
        } finally {
            $this->assertReadOnly($db);
            $this->assertCount(2, $db->issuedBuilders);
        }
    }

    public function testSelfAssessmentOnAPoolBehindOutstandingRequiredPoolsIsRefused(): void {
        $this->pools->method('find')->willThrowException(new DoesNotExistException('not owner'));
        $this->shares->method('findByPoolAndUser')->willReturn(null);
        $this->courses->method('isPoolModeClosedByCourses')->willReturn(false);
        $this->courses->expects($this->atLeastOnce())->method('isPoolLockedByRequiredPools')->with(5, 'alice')->willReturn(true);
        $db = new FakeDbConnection([$this->row($this->item()), $this->row(['id' => 1])]);
        $this->expectNoReviewEffects();
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Required pools must be completed first');
        try {
            $this->service($db)->recordSelfRatedReview(77, 'alice', 2);
        } finally {
            $this->assertReadOnly($db);
            $this->assertCount(2, $db->issuedBuilders);
        }
    }

    public function testSelfAssessmentConflictRollsBackWithoutRewards(): void {
        $this->pools->method('find')->willReturn(new Pool());
        $update = new FakeQueryBuilder(null, 0);
        $db = new FakeDbConnection([$this->row($this->item()), $this->row(false), $update]);
        $this->expectNoReviewEffects();
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Concurrent modification — please retry');
        try {
            $this->service($db)->recordSelfRatedReview(77, 'alice', 2);
        } finally {
            $this->assertSame(['id' => 77, 'box' => 2, 'correct_count' => 4, 'incorrect_count' => 2], $this->conditions($update));
            $this->assertSame(1, $db->rollBackCalls);
            $this->assertSame(0, $db->commitCalls);
            $this->assertSame([], $this->cache->cache->removedKeys);
        }
    }

    public function testEnsureItemCreatesOnceAndReturnsTheSameIdOnRetry(): void {
        $this->questions->expects($this->exactly(2))->method('hasPoolAccess')->with(5, 'alice')->willReturn(true);
        $insert = new FakeQueryBuilder(null, 1, 77);
        $db = new FakeDbConnection([
            $this->row(['id' => 10]), $this->row(false), $insert,
            $this->row(['id' => 10]), $this->row(['id' => 77]),
        ]);
        $service = $this->service($db);
        $before = time();
        $this->assertSame(77, $service->ensureItem('alice', 5, 10));
        $this->assertSame(77, $service->ensureItem('alice', 5, 10));

        $this->assertSame('learning_leitner_items', $insert->table);
        $values = array_map(static fn(array $p) => $p['value'], $insert->insertValues);
        $this->assertGreaterThanOrEqual($before, $values['next_review']);
        $this->assertLessThanOrEqual(time(), $values['next_review']);
        unset($values['next_review']);
        $this->assertSame([
            'user_id' => 'alice', 'pool_id' => 5, 'question_id' => 10,
            'box' => 1, 'correct_count' => 0, 'incorrect_count' => 0,
        ], $values);
        $this->assertSame(['id' => 10, 'pool_id' => 5], $this->conditions($db->issuedBuilders[0]));
        $this->assertSame(['user_id' => 'alice', 'question_id' => 10], $this->conditions($db->issuedBuilders[1]));
        $this->assertSame(1, $db->beginTransactionCalls);
        $this->assertSame(1, $db->commitCalls);
        $this->assertSame(0, $db->rollBackCalls);
        $this->assertCount(1, array_filter($db->issuedBuilders, static fn($qb) => $qb->operation !== null));
    }

    public function testEnsureItemReusesAnItemFromAnotherPoolWithoutResettingIt(): void {
        // The question now belongs to pool 8; its existing item still carries pool 5.
        $this->questions->expects($this->once())->method('hasPoolAccess')->with(8, 'alice')->willReturn(true);
        $existing = $this->row(['id' => 77, 'pool_id' => 5]);
        $db = new FakeDbConnection([$this->row(['id' => 10]), $existing]);

        $this->assertSame(77, $this->service($db)->ensureItem('alice', 8, 10));
        $this->assertSame(['user_id' => 'alice', 'question_id' => 10], $this->conditions($existing),
            'The UNIQUE key is user_id + question_id, without pool_id');
        $this->assertReadOnly($db);
    }

    public function testEnsureItemChecksPoolAccessBeforeReadingItems(): void {
        $this->questions->expects($this->once())->method('hasPoolAccess')->with(5, 'bob')->willReturn(false);
        $db = new FakeDbConnection();
        $this->expectException(ForbiddenException::class);
        try {
            $this->service($db)->ensureItem('bob', 5, 10);
        } finally {
            $this->assertSame([], $db->issuedBuilders);
            $this->assertReadOnly($db);
        }
    }

    public function testEnsureItemRefusesAPoolBehindOutstandingRequiredPools(): void {
        // The tutor's next_card has no course id: a pool reachable only through a course that
        // still locks it must not get a card.
        $this->questions->method('hasPoolAccess')->with(5, 'alice')->willReturn(true);
        $this->pools->method('find')->willThrowException(new DoesNotExistException('not owner'));
        $this->shares->method('findByPoolAndUser')->willReturn(null);
        $this->courses->expects($this->once())->method('isPoolLockedByRequiredPools')->with(5, 'alice')->willReturn(true);
        $db = new FakeDbConnection();
        $this->expectException(ForbiddenException::class);
        try {
            $this->service($db)->ensureItem('alice', 5, 10);
        } finally {
            $this->assertSame([], $db->issuedBuilders);
            $this->assertReadOnly($db);
        }
    }

    public function testEnsureItemKeepsADirectlySharedPoolOpenDespiteACourseLock(): void {
        $this->questions->method('hasPoolAccess')->willReturn(true);
        $this->pools->method('find')->willThrowException(new DoesNotExistException('not owner'));
        $this->shares->method('findByPoolAndUser')->willReturn(new \OCA\Learning\Db\PoolShare());
        $this->courses->expects($this->never())->method('isPoolLockedByRequiredPools');
        $db = new FakeDbConnection([$this->row(['id' => 10]), $this->row(['id' => 77])]);
        $this->assertSame(77, $this->service($db)->ensureItem('alice', 5, 10));
    }

    public function testEnsureItemRejectsAQuestionOutsideTheAuthorizedPool(): void {
        $this->questions->method('hasPoolAccess')->willReturn(true);
        $question = $this->row(false);
        $db = new FakeDbConnection([$question, $this->row(['id' => 77])]);
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->service($db)->ensureItem('alice', 5, 999);
        } finally {
            $this->assertSame(['id' => 999, 'pool_id' => 5], $this->conditions($question));
            $this->assertCount(1, $db->issuedBuilders);
            $this->assertReadOnly($db);
        }
    }

    public function testEnsureItemReReadsTheWinnerAfterRollingBackAUniqueConflict(): void {
        $this->questions->method('hasPoolAccess')->willReturn(true);
        $winner = $this->getMockBuilder(FakeQueryBuilder::class)->onlyMethods(['executeQuery'])->getMock();
        $db = new FakeDbConnection([
            $this->row(['id' => 10]), $this->row(false),
            $this->failingInsert(new DbException(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION)),
            $winner,
        ]);
        $winner->expects($this->once())->method('executeQuery')->willReturnCallback(function () use ($db): FakeResult {
            $this->assertSame(1, $db->rollBackCalls, 'PostgreSQL requires rollback before re-reading');
            $this->assertFalse($db->inTransaction());
            return FakeResult::fromFetch(['id' => 88]);
        });

        $this->assertSame(88, $this->service($db)->ensureItem('alice', 5, 10));
        $this->assertSame(['user_id' => 'alice', 'question_id' => 10], $this->conditions($winner));
        $this->assertSame(1, $db->beginTransactionCalls);
        $this->assertSame(0, $db->commitCalls);
    }

    public static function insertFailures(): iterable {
        yield 'deadlock is not a duplicate' => [DbException::REASON_DEADLOCK, false];
        yield 'duplicate without a surviving row' => [DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION, true];
    }

    #[DataProvider('insertFailures')]
    public function testEnsureItemDoesNotHideInsertFailures(int $reason, bool $reRead): void {
        $this->questions->method('hasPoolAccess')->willReturn(true);
        $failure = new DbException($reason, 'insert failed');
        $db = new FakeDbConnection([
            $this->row(['id' => 10]), $this->row(false), $this->failingInsert($failure), $this->row(false),
        ]);
        try {
            $this->service($db)->ensureItem('alice', 5, 10);
            $this->fail('The insert error must propagate');
        } catch (DbException $e) {
            $this->assertSame($failure, $e);
        }
        $this->assertSame(1, $db->rollBackCalls);
        $this->assertSame(0, $db->commitCalls);
        $this->assertCount($reRead ? 4 : 3, $db->issuedBuilders);
    }

    private function failingInsert(\Throwable $error): FakeQueryBuilder {
        return new class($error) extends FakeQueryBuilder {
            public function __construct(private \Throwable $error) {
                parent::__construct();
            }
            public function executeStatement(): int {
                throw $this->error;
            }
        };
    }

    private function expectNoReviewEffects(): void {
        $this->xp->expects($this->never())->method('incrementLeitnerXp');
        $this->xp->expects($this->never())->method('syncLevel');
        $this->badges->expects($this->never())->method('checkAndAward');
        $this->badges->expects($this->never())->method('dispatchNotifications');
        $this->profile->expects($this->never())->method('invalidateCache');
    }

    private function assertReadOnly(FakeDbConnection $db): void {
        $this->assertSame(0, $db->beginTransactionCalls);
        $this->assertSame(0, $db->commitCalls);
        $this->assertSame(0, $db->rollBackCalls);
        $this->assertSame([], $this->cache->cache->removedKeys);
        foreach ($db->issuedBuilders as $builder) {
            $this->assertNull($builder->operation);
        }
    }

    private function row(array|false $row): FakeQueryBuilder {
        return new FakeQueryBuilder(FakeResult::fromFetch($row));
    }

    private function item(): array {
        return [
            'id' => 77, 'question_id' => 10, 'pool_id' => 5, 'user_id' => 'alice', 'box' => 2,
            'next_review' => 123, 'correct_count' => 4, 'incorrect_count' => 2,
            'last_rating' => null, 'stability' => null, 'difficulty' => null, 'last_reviewed' => null,
        ];
    }

    private function conditions(FakeQueryBuilder $qb): array {
        $conditions = [];
        foreach ([...$qb->whereCalls, ...$qb->andWhereCalls] as $condition) {
            if ($condition['type'] === 'eq') {
                $conditions[$condition['left']] = $condition['right']['value'];
            }
        }
        return $conditions;
    }

    private function service(FakeDbConnection $db): LeitnerService {
        $streak = $this->createMock(StreakService::class);
        $streak->method('getStreak')->willReturn(['current_streak' => 0]);
        $translation = $this->createMock(TranslationService::class);
        $translation->method('normalizeLang')->willReturn(null);
        $translation->method('translateAnswerRows')->willReturnArgument(0);
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturn('');
        return new LeitnerService($db, $this->pools, $this->shares, $this->badges, $streak, $this->xp,
            $this->cache, $translation, $config, $this->courses, $this->profile, new FsrsService(),
            $this->createMock(RichFeedbackService::class), null, $this->questions);
    }
}
