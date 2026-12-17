<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Pool;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseModeClosedException;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\FsrsService;
use OCA\Learning\Service\ForbiddenException;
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
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** S6a: public answerQuestion contract, captured before extracting the review write phase. */
#[AllowMockObjectsWithoutExpectations]
final class LeitnerServiceCharacterizationTest extends TestCase {
    private BadgeService&MockObject $badges;
    private XpService&MockObject $xp;
    private LernprofilService&MockObject $profile;
    private PoolMapper&MockObject $pools;
    private PoolShareMapper&MockObject $shares;
    private CourseService&MockObject $courses;
    private RichFeedbackService&MockObject $feedback;
    private FakeCacheFactory $cache;

    protected function setUp(): void {
        $this->badges = $this->createMock(BadgeService::class);
        $this->xp = $this->createMock(XpService::class);
        $this->xp->method('calculateXp')->willReturn(['level' => 2]);
        $this->xp->method('applyMultiplier')->willReturnArgument(0);
        $this->profile = $this->createMock(LernprofilService::class);
        $this->pools = $this->createMock(PoolMapper::class);
        $this->shares = $this->createMock(PoolShareMapper::class);
        $this->courses = $this->createMock(CourseService::class);
        $this->feedback = $this->createMock(RichFeedbackService::class);
        $this->cache = new FakeCacheFactory();
    }

    public static function answers(): iterable {
        $cases = [
            'single correct default' => ['single', true, null],
            'single wrong forces again' => ['single', false, 4],
            'single hard' => ['single', true, 2],
            'single good' => ['single', true, 3],
            'single easy remains supported' => ['single', true, 4],
            'multi exact' => ['multi', true, 3],
            'multi partial' => ['multi', false, 3],
            'open accepted typo' => ['open', true, 3],
            'open wrong' => ['open', false, 3],
            'pbq correct' => ['pbq', true, 3],
            'pbq wrong' => ['pbq', false, 3],
        ];
        foreach ($cases as $name => $case) {
            yield $name => [...$case, false];
            yield $name . ' preview' => [...$case, true];
        }
    }

    #[DataProvider('answers')]
    public function testScoringAndPreviewContract(string $type, bool $correct, ?int $rating, bool $preview): void {
        $item = $this->item();
        $resolvedRating = $correct ? ($rating ?? 3) : 1;
        [$db, $update] = $this->database($type, $correct, $item, $preview);
        $this->pools->method('find')->willReturn(new Pool());
        $this->feedback->expects($this->once())->method('forQuestion')->with(10, 'de')
            ->willReturn(['key_takeaway' => 'Feedback after submission']);
        $this->profile->expects($preview ? $this->never() : $this->once())->method('invalidateCache')->with('alice');
        $this->xp->expects(!$preview && $correct ? $this->once() : $this->never())
            ->method('incrementLeitnerXp')->with('alice', $resolvedRating === 2 ? 2 : ($resolvedRating === 4 ? 7 : 5), true);
        $this->xp->expects(!$preview && $correct ? $this->once() : $this->never())->method('syncLevel')->with('alice');
        $this->badges->expects($this->never())->method('checkAndAward');
        $this->badges->expects($this->never())->method('dispatchNotifications');

        $before = time();
        $response = $this->answer($this->service($db), $type, $correct, $rating, $preview);

        $this->assertSame($correct, $response['correct']);
        $this->assertSame($preview, $response['preview']);
        $this->assertSame($preview, $response['awaiting_rating']);
        $this->assertTrue($response['first_fsrs_review']);
        $this->assertSame(2, $response['old_box']);
        $this->assertSame($preview ? 2 : ($resolvedRating === 1 ? 1 : ($resolvedRating === 2 ? 2 : 3)), $response['new_box']);
        $this->assertSame($preview ? null : $resolvedRating, $response['rating']);
        $this->assertSame([], $response['newly_earned_badges']);
        $this->assertSame(2, $response['level_before']);
        $this->assertSame(2, $response['level_after']);
        $this->assertSame(['key_takeaway' => 'Feedback after submission'], $response['rich_feedback']);
        $this->assertSame($type === 'pbq' ? ($correct ? 3 : 0) : null, $response['pbq_points']);
        $this->assertSame($type === 'pbq' ? 3 : null, $response['pbq_max_points']);
        $this->assertSame('Translated model', $response['correct_answer_text']);
        if ($type === 'open') {
            $this->assertSame($correct ? 'firewal' : 'banana', $response['user_answer_text']);
            $this->assertArrayNotHasKey('correct_answer_ids', $response);
        } else {
            $this->assertSame([11, 12], $response['correct_answer_ids']);
            $this->assertSame(['Translated model', 'Second model'], $response['correct_answer_texts']);
        }
        $this->assertSame($preview ? 0 : 1, $db->beginTransactionCalls);
        $this->assertSame($preview ? 0 : 1, $db->commitCalls);
        $this->assertSame(0, $db->rollBackCalls);
        $this->assertSame($preview ? [] : ['user_state_alice'], $this->cache->cache->removedKeys);
        if ($preview) {
            $this->assertSame($item['next_review'], $response['next_review']);
            foreach (['stability', 'difficulty', 'retrievability', 'interval_days'] as $key) {
                $this->assertNull($response[$key]);
            }
            foreach ($db->issuedBuilders as $builder) {
                $this->assertNull($builder->operation, 'Preview must not insert, update or delete');
            }
        } else {
            $expectedFsrs = (new FsrsService())->initializeFromRating($resolvedRating);
            foreach (['stability', 'difficulty', 'retrievability', 'interval_days'] as $key) {
                $this->assertSame($expectedFsrs[$key], $response[$key]);
            }
            $this->assertGreaterThanOrEqual($before + $expectedFsrs['interval_days'] * 86400, $response['next_review']);
            $this->assertLessThanOrEqual(time() + $expectedFsrs['interval_days'] * 86400, $response['next_review']);
            $this->assertSame('learning_leitner_items', $update->table);
            $this->assertSame($response['new_box'], $update->setCalls['box']['value']);
            $this->assertSame($response['next_review'], $update->setCalls['next_review']['value']);
            $this->assertSame($response['stability'], $update->setCalls['stability']['value']);
            $this->assertSame($response['difficulty'], $update->setCalls['difficulty']['value']);
            $this->assertSame($resolvedRating, $update->setCalls['last_rating']['value']);
            $this->assertSame(4 + (int)$correct, $update->setCalls['correct_count']['value']);
            $this->assertSame(2 + (int)!$correct, $update->setCalls['incorrect_count']['value']);
            $this->assertGreaterThanOrEqual($before, $update->setCalls['last_reviewed']['value']);
            $this->assertSame(['id' => 77, 'box' => 2, 'correct_count' => 4, 'incorrect_count' => 2],
                $this->conditions($update));
        }
        $this->assertSame(['id' => 77, 'user_id' => 'alice'], $this->conditions($db->issuedBuilders[0]));
    }

    public function testPromotionIntoBoxFiveAwardsMasteryOnceAfterCommit(): void {
        [$db, $update, $stats] = $this->database('single', true, $this->item(['box' => 4]));
        $badge = ['id' => 'mastery', 'name' => 'Mastery'];
        $this->pools->method('find')->willReturn(new Pool());
        $this->badges->expects($this->once())->method('checkAndAward')->with('alice', 'leitner_mastery', [], false)
            ->willReturnCallback(function () use ($db, $badge): array {
                $this->assertTrue($db->inTransaction());
                return [$badge];
            });
        $this->xp->expects($this->once())->method('incrementLeitnerXp')->with('alice', 30, true)
            ->willReturnCallback(function () use ($db): void { $this->assertTrue($db->inTransaction()); });
        $this->xp->expects($this->once())->method('syncLevel')->willReturnCallback(function () use ($db): void {
            $this->assertSame(1, $db->commitCalls);
            $this->assertFalse($db->inTransaction());
        });
        $this->badges->expects($this->once())->method('dispatchNotifications')->with('alice', [$badge])
            ->willReturnCallback(function () use ($db): void { $this->assertSame(1, $db->commitCalls); });

        $response = $this->answer($this->service($db));

        $this->assertSame(30, $response['xp_gained'], 'rating XP plus mastery bonus');
        $this->assertSame(5, $update->setCalls['box']['value']);
        $this->assertSame('learning_user_stats', $stats->table);
        $this->assertSame('total_mastered + 1', $stats->setCalls['total_mastered']);
        $this->assertSame(['user_id' => 'alice'], $this->conditions($stats));
        $this->assertSame([$badge], $response['newly_earned_badges']);
    }

    public function testBoxFiveToFiveDoesNotAwardMasteryAgain(): void {
        [$db] = $this->database('single', true, $this->item(['box' => 5]));
        $this->pools->method('find')->willReturn(new Pool());
        $this->badges->expects($this->never())->method('checkAndAward');
        $this->xp->expects($this->once())->method('incrementLeitnerXp')->with('alice', 5, true);
        $response = $this->answer($this->service($db));
        $this->assertSame(5, $response['new_box']);
        $this->assertSame(5, $response['xp_gained'], 'the response reports the XP it awarded');
        $this->assertCount(1, array_filter($db->issuedBuilders, static fn($qb) => $qb->operation !== null));
    }

    public function testDemotionFromBoxFiveDecrementsMasteredWithoutGoingNegative(): void {
        [$db, $update, $stats] = $this->database('single', false, $this->item(['box' => 5]));
        $this->pools->method('find')->willReturn(new Pool());
        $this->xp->expects($this->never())->method('incrementLeitnerXp');
        $this->xp->expects($this->never())->method('updateUserStats');
        $this->badges->expects($this->never())->method('checkAndAward');

        $response = $this->answer($this->service($db), 'single', false);

        $this->assertSame(0, $response['xp_gained']);
        $this->assertSame(1, $response['new_box']);
        $this->assertSame(1, $update->setCalls['last_rating']['value']);
        $this->assertSame('CASE WHEN total_mastered > 0 THEN total_mastered - 1 ELSE 0 END', $stats->setCalls['total_mastered']);
        $this->assertSame(['user_id' => 'alice'], $this->conditions($stats));
        $this->assertSame(1, $db->commitCalls);
    }

    public function testOptimisticConflictRollsBackWithoutRewardsOrInvalidation(): void {
        [$db, $update] = $this->database('single', true, $this->item(['box' => 5]), false, false, 0);
        $this->pools->method('find')->willReturn(new Pool());
        $this->xp->expects($this->never())->method('incrementLeitnerXp');
        $this->xp->expects($this->never())->method('syncLevel');
        $this->badges->expects($this->never())->method('checkAndAward');
        $this->badges->expects($this->never())->method('dispatchNotifications');
        $this->profile->expects($this->never())->method('invalidateCache');
        $this->feedback->expects($this->never())->method('forQuestion');

        try {
            $this->answer($this->service($db));
            $this->fail('A lost optimistic update must fail');
        } catch (\Exception $e) {
            $this->assertSame('Concurrent modification — please retry', $e->getMessage());
        }
        $this->assertSame(['id' => 77, 'box' => 5, 'correct_count' => 4, 'incorrect_count' => 2], $this->conditions($update));
        $this->assertSame(1, $db->beginTransactionCalls);
        $this->assertSame(0, $db->commitCalls);
        $this->assertSame(1, $db->rollBackCalls);
        $this->assertSame([], $this->cache->cache->removedKeys);
    }

    public static function examCases(): iterable {
        foreach (['single', 'multi', 'open', 'pbq'] as $type) {
            yield $type => [$type, false];
            yield $type . ' preview' => [$type, true];
        }
    }

    #[DataProvider('examCases')]
    public function testActiveExamRefusesTheAnswerBeforeGrading(string $type, bool $preview): void {
        [$db] = $this->database($type, true, $this->item(), $preview, true);
        $this->pools->method('find')->willReturn(new Pool());
        $this->feedback->expects($this->never())->method('forQuestion');
        $this->xp->expects($this->never())->method('incrementLeitnerXp');
        try {
            $this->answer($this->service($db), $type, true, 3, $preview);
            $this->fail('A running counting exam must refuse the answer (5.23.1: no yes/no oracle)');
        } catch (ForbiddenException $e) {
            $this->assertSame('Not available during active exam', $e->getMessage());
        }
        $this->assertSame(0, $db->beginTransactionCalls, 'Nothing is recorded during an exam');
        $this->assertCount(2, $db->issuedBuilders, 'Refused before the question is read');
        $conditions = $this->conditions($db->issuedBuilders[1]);
        $this->assertSame(5, $conditions['pool_id']);
        $this->assertSame('alice', $conditions['user_id']);
        $this->assertSame('exam', $conditions['mode']);
    }

    public function testClosedCourseModeStopsBeforeScoringOrWriting(): void {
        // 5.23.1: a course-only learner first passes the course-membership check (second query).
        $db = new FakeDbConnection([new FakeQueryBuilder(FakeResult::fromFetch($this->item())),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1]))]);
        $this->pools->method('find')->willThrowException(new DoesNotExistException('not owner'));
        $this->shares->method('findByPoolAndUser')->willReturn(null);
        $this->courses->expects($this->once())->method('isPoolModeClosedByCourses')->with(5, 'alice', 'leitner', null)->willReturn(true);
        $this->xp->expects($this->never())->method('incrementLeitnerXp');
        $this->feedback->expects($this->never())->method('forQuestion');

        try {
            $this->answer($this->service($db));
            $this->fail('Closed Leitner mode must reject the answer');
        } catch (CourseModeClosedException $e) {
            $this->assertCount(2, $db->issuedBuilders);
            $this->assertSame(0, $db->beginTransactionCalls);
        }
    }

    public function testDailyGoalBonusIsAwardedAfterCommit(): void {
        [$db] = $this->database('single', false, $this->item(), cardsToday: 20);
        $this->pools->method('find')->willReturn(new Pool());
        $this->xp->expects($this->once())->method('incrementLeitnerXp')->with('alice', 10)
            ->willReturnCallback(function () use ($db): void {
                $this->assertSame(1, $db->commitCalls);
                $this->assertFalse($db->inTransaction());
            });
        $this->answer($this->service($db), 'single', false);
    }

    private function item(array $overrides = []): array {
        return array_replace([
            'id' => 77, 'question_id' => 10, 'pool_id' => 5, 'user_id' => 'alice', 'box' => 2,
            'next_review' => 123, 'correct_count' => 4, 'incorrect_count' => 2,
            'last_rating' => null, 'stability' => null, 'difficulty' => null, 'last_reviewed' => null,
        ], $overrides);
    }

    /** @return array{FakeDbConnection, FakeQueryBuilder, FakeQueryBuilder} */
    private function database(string $type, bool $correct, array $item, bool $preview = false, bool $exam = false, int $affected = 1, int $cardsToday = 1): array {
        // 5.23.1: answerQuestion() refuses a pool with a running counting exam before it grades.
        $builders = [new FakeQueryBuilder(FakeResult::fromFetch($item)),
            new FakeQueryBuilder(FakeResult::fromFetch($exam ? ['id' => 99, 'time_limit_seconds' => 0] : false))];
        if ($exam) {
            return [new FakeDbConnection($builders), new FakeQueryBuilder(null, $affected), new FakeQueryBuilder(null, 1)];
        }
        $builders[] = new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => $type]));
        if ($type === 'open') {
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'firewall']]));
        } elseif ($type === 'multi') {
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetch(['cnt' => $correct ? 2 : 1]));
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'A'], ['id' => 12, 'text' => 'B']]));
        } elseif ($type === 'pbq') {
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetch(['pbq_subtype' => 'ranking',
                'pbq_config' => json_encode(['items' => [
                    ['id' => 'a', 'correct_position' => 1], ['id' => 'b', 'correct_position' => 2], ['id' => 'c', 'correct_position' => 3],
                ]]) ]));
        } else {
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => $correct]));
            if ($correct) {
                // 5.23.1: a chosen correct answer still counts only if it is the question's only correct one.
                $builders[] = new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11]]));
            }
        }
        $update = new FakeQueryBuilder(null, $affected);
        $stats = new FakeQueryBuilder(null, 1);
        if (!$preview) {
            $builders[] = $update;
            if (($item['box'] === 4 && $correct) || ($item['box'] === 5 && !$correct)) {
                $builders[] = $stats;
            }
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetch(['cnt' => $cardsToday]));
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetch(['daily_goal' => 20]));
        }
        $builders[] = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $builders[] = new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'Model'], ['id' => 12, 'text' => 'Second model']]));
        return [new FakeDbConnection($builders), $update, $stats];
    }

    private function answer(LeitnerService $service, string $type = 'single', bool $correct = true, ?int $rating = 3, bool $preview = false): array {
        return $service->answerQuestion(77, 11, 'alice',
            $type === 'multi' ? ($correct ? [12, 11] : [11]) : null,
            $type === 'open' ? ($correct ? 'firewal' : 'banana') : null,
            $type === 'pbq' ? ($correct ? ['a' => 1, 'b' => 2, 'c' => 3] : ['a' => 3, 'b' => 1, 'c' => 2]) : null,
            $rating, $preview, 'de');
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
        $streak->method('getStreak')->willReturn(['current_streak' => 7]);
        $translation = $this->createMock(TranslationService::class);
        $translation->method('normalizeLang')->willReturnArgument(0);
        $translation->method('translateAnswerRows')->willReturnCallback(static function (array $rows, ?string $lang): array {
            if ($lang === 'de' && $rows !== []) {
                $rows[0]['text'] = 'Translated model';
            }
            return $rows;
        });
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturn('');
        return new LeitnerService($db, $this->pools, $this->shares, $this->badges, $streak, $this->xp,
            $this->cache, $translation, $config, $this->courses, $this->profile, new FsrsService(), $this->feedback);
    }
}
