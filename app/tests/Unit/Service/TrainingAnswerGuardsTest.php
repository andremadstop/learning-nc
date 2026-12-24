<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\AnswerMapper;
use OCA\Learning\Db\Pool;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Db\Question;
use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\NoteGeneratorService;
use OCA\Learning\Service\RichFeedbackService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\TelosService;
use OCA\Learning\Service\TrainingService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\VideoProgressService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeCacheFactory;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCA\Learning\Tests\Support\QuestionPoolStub;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Training sessions: exact grading of multiple-choice questions, no score while a counting exam
 * runs, no hidden instructor note, current pool access for answers and live questions, and the
 * required-pool lock without a course id.
 */
#[AllowMockObjectsWithoutExpectations]
final class TrainingAnswerGuardsTest extends TestCase {
    use QuestionPoolStub;

    /** @param list<int> $ownedPools pools the user owns; every other pool is reachable only through a course */
    private function service(
        FakeDbConnection $db,
        array $ownedPools = [42],
        ?QuestionMapper $questions = null,
        ?AnswerMapper $answers = null,
        ?CourseService $courseService = null,
    ): TrainingService {
        $pools = $this->createMock(PoolMapper::class);
        $pools->method('find')->willReturnCallback(static function (int $poolId) use ($ownedPools): Pool {
            if (in_array($poolId, $ownedPools, true)) {
                return new Pool();
            }
            throw new DoesNotExistException('not the owner');
        });
        $shares = $this->createMock(PoolShareMapper::class);
        $shares->method('findByPoolAndUser')->willReturn(null);
        $translation = $this->createMock(TranslationService::class);
        $translation->method('normalizeLang')->willReturn(null);
        $translation->method('translateQuestions')->willReturnCallback(static fn(array $q): array => $q);
        $translation->method('translateAnswerRows')->willReturnCallback(static fn(array $rows): array => $rows);
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturn('');
        $streak = $this->createMock(StreakService::class);
        $streak->method('getStreak')->willReturn(['current_streak' => 0]);
        if ($courseService === null) {
            $courseService = $this->createMock(CourseService::class);
            $courseService->method('getGatedCourseIdsForPool')->willReturn([]);
        }
        $rich = $this->createMock(RichFeedbackService::class);
        $rich->method('forQuestion')->willReturn(null);
        $xp = $this->createMock(XpService::class);
        $xp->method('calculateXp')->willReturn(['level' => 1]);

        return new TrainingService(
            $db,
            $questions ?? $this->createMock(QuestionMapper::class),
            $answers ?? $this->createMock(AnswerMapper::class),
            $pools,
            $shares,
            $this->createMock(BadgeService::class),
            $streak,
            $xp,
            new FakeCacheFactory(),
            $translation,
            $config,
            $this->createMock(LoggerInterface::class),
            $courseService,
            $this->createMock(LernprofilService::class),
            $this->createMock(NoteGeneratorService::class),
            $this->createMock(VideoProgressService::class),
            $this->createMock(TelosService::class),
            $rich,
        );
    }

    /** @return array<string, mixed> */
    private function session(string $mode = 'training', ?int $completedAt = null, int $correct = 0): array {
        return ['id' => 500, 'pool_id' => 42, 'user_id' => 'alice', 'mode' => $mode, 'exam_kind' => null, 'course_id' => null,
            'started_at' => time() - 60, 'completed_at' => $completedAt, 'time_limit_seconds' => null, 'attempt_no' => null,
            'total_questions' => 2, 'correct_answers' => $correct, 'question_order_json' => json_encode([10, 11])];
    }

    private function incrementedScore(FakeDbConnection $db): bool {
        foreach ($db->executedStatements as $statement) {
            if (str_contains($statement['sql'], 'correct_answers = correct_answers + 1')) {
                return true;
            }
        }
        return false;
    }

    /**
     * A counting exam's batch: one correct option of a multiple-choice question, sent as a single
     * answerId, must not count as the full answer.
     */
    public function testABatchWithASingleAnswerIdOnAMultipleChoiceQuestionScoresNothing(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('exam'))),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10])),                       // question of the pool
            new FakeQueryBuilder(FakeResult::fromFetch(false)),                              // not answered yet
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'multi'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),             // the chosen option is correct
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'A'], ['id' => 12, 'text' => 'B']]), 1), // all correct options
            new FakeQueryBuilder(new FakeResult(), 1),                                       // insert
        ]);

        $this->service($db)->submitBatch(500, [['questionId' => 10, 'answerId' => 11]], 'alice');

        $this->assertFalse($this->incrementedScore($db), 'one of two correct options must not raise the score');
    }

    public function testASingleSubmitWithASingleAnswerIdOnAMultipleChoiceQuestionIsNotCorrect(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session())),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),                              // no running exam on the pool
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'multi'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => '1'])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'A'], ['id' => 12, 'text' => 'B']]), 1),
            new FakeQueryBuilder(new FakeResult(), 1),
        ]);

        $result = $this->service($db)->submitAnswer(500, 10, 11, 'alice');

        $this->assertFalse($result['is_correct']);
        $this->assertFalse($this->incrementedScore($db));
    }

    public function testTheOnlyCorrectOptionOfASingleChoiceQuestionStillScores(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('exam'))),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'single'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'A']]), 1),
            new FakeQueryBuilder(new FakeResult(), 1),
        ]);

        $this->service($db)->submitBatch(500, [['questionId' => 10, 'answerId' => 11]], 'alice');

        $this->assertTrue($this->incrementedScore($db));
        $this->assertSame([1, 1, 0], [$db->beginTransactionCalls, $db->commitCalls, $db->rollBackCalls]);
    }

    /** A stored answer without its point stayed so for good: the retry skips an answered question. */
    public function testAnAnswerWhosePointCannotBeCountedIsNotStored(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('exam'))),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'single'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => true])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 11, 'text' => 'A']]), 1),
            new FakeQueryBuilder(new FakeResult(), 1),
        ]);
        $db->statementFailure = new \RuntimeException('lock timeout');

        try {
            $this->service($db)->submitBatch(500, [['questionId' => 10, 'answerId' => 11]], 'alice');
            $this->fail('the failure was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('lock timeout', $e->getMessage());
        }
        $this->assertSame([1, 0, 1], [$db->beginTransactionCalls, $db->commitCalls, $db->rollBackCalls]);
    }

    /**
     * The status of a running counting exam does not tell the score: one answer per batch and the
     * change of correct_answers in the status revealed whether it was right.
     */
    public function testTheStatusOfARunningCountingExamWithholdsTheScore(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('exam', null, 1))),
        ]);

        $status = $this->service($db)->getSessionStatus(500, 'alice');

        $this->assertNull($status['correct_answers']);
    }

    public function testTheStatusOfATrainingSessionWithholdsTheScoreWhileACountingExamRunsOnThePool(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', null, 1))),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 7, 'pool_id' => 42, 'mode' => 'exam', 'started_at' => time() - 60, 'completed_at' => null, 'time_limit_seconds' => null]])),
        ]);

        $status = $this->service($db)->getSessionStatus(500, 'alice');

        $this->assertNull($status['correct_answers']);
    }

    public function testTheStatusOfACompletedExamAndOfAFreeTrainingKeepsTheScore(): void {
        $completed = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('exam', time() - 10, 1))),
        ]);
        $this->assertSame(1, $this->service($completed)->getSessionStatus(500, 'alice')['correct_answers']);

        $training = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', null, 1))),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])), // no exam on the pool
        ]);
        $this->assertSame(1, $this->service($training)->getSessionStatus(500, 'alice')['correct_answers']);
    }

    /** @return list<array<string, mixed>> a running counting exam on pool 42 */
    private function runningExamOnThePool(): array {
        return [['id' => 7, 'pool_id' => 42, 'mode' => 'exam', 'started_at' => time() - 60, 'completed_at' => null, 'time_limit_seconds' => null]];
    }

    /**
     * A training session finished during a counting exam on its pool: its final score holds the
     * answers taken during the exam, so the status tells it no more than the open session did.
     */
    public function testTheStatusOfATrainingCompletedDuringACountingExamOnThePoolWithholdsTheScore(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', time() - 10, 1))),
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->runningExamOnThePool())),
        ]);

        $this->assertNull($this->service($db)->getSessionStatus(500, 'alice')['correct_answers']);
    }

    public function testTheStatusOfACompletedTrainingWithoutAnExamKeepsTheScore(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', time() - 10, 1))),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
        ]);

        $this->assertSame(1, $this->service($db)->getSessionStatus(500, 'alice')['correct_answers']);
    }

    /**
     * @param list<array<string, mixed>> $examsOnThePool what the running-exam lookup finds
     * @return array<string, mixed>
     */
    private function completeTraining(array $examsOnThePool): array {
        $done = $this->session('training', time(), 1);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', null, 1))),
            new FakeQueryBuilder(new FakeResult(), 1),                          // completed_at set
            new FakeQueryBuilder(FakeResult::fromFetch($done)),
            new FakeQueryBuilder(FakeResult::fromFetch(['avg_pct' => 20])),     // average accuracy
            new FakeQueryBuilder(new FakeResult(), 1),                          // audit event
            new FakeQueryBuilder(FakeResult::fromFetchAll($examsOnThePool)),
        ]);
        return $this->service($db)->completeSession(500, 'alice');
    }

    /**
     * Completing a training session during a counting exam on its pool tells neither the score nor
     * anything derived from it; the session itself is completed as usual.
     */
    public function testCompletingATrainingDuringACountingExamOnThePoolWithholdsTheScore(): void {
        $result = $this->completeTraining($this->runningExamOnThePool());

        $this->assertSame(500, $result['session_id']);
        $this->assertNull($result['correct_answers']);
        $this->assertNull($result['score_percentage']);
        $this->assertNull($result['average_accuracy']);
        $this->assertFalse($result['is_personal_best']);
        $this->assertSame(0, $result['improvement']);
        // Session XP is counted from the correct answers.
        $this->assertArrayHasKey('xp_earned', $result);
        $this->assertNull($result['xp_earned']);
    }

    public function testCompletingATrainingWithoutAnExamKeepsTheScore(): void {
        $result = $this->completeTraining([]);

        $this->assertSame(1, $result['correct_answers']);
        $this->assertEqualsWithDelta(50.0, $result['score_percentage'], 0.001);
    }

    public function testCompletingAnAlreadyCompletedTrainingDuringACountingExamOnThePoolWithholdsTheScore(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', time() - 10, 1))),
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->runningExamOnThePool())),
        ]);

        $result = $this->service($db)->completeSession(500, 'alice');

        $this->assertNull($result['correct_answers']);
        $this->assertNull($result['score_percentage']);
    }

    /** Lost the race against a parallel completion: the existing result is withheld the same way. */
    public function testALostCompletionRaceDuringACountingExamOnThePoolWithholdsTheScore(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', null, 1))),
            new FakeQueryBuilder(new FakeResult(), 0),                          // someone else completed it
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', time(), 1))),
            new FakeQueryBuilder(FakeResult::fromFetchAll($this->runningExamOnThePool())),
        ]);

        $result = $this->service($db)->completeSession(500, 'alice');

        $this->assertNull($result['correct_answers']);
        $this->assertNull($result['score_percentage']);
    }

    /** A hidden instructor note is for the pool's editors; the training payload never carries it. */
    public function testTheTrainingPayloadCarriesNoHiddenInstructorNote(): void {
        $hidden = $this->question(10, 'Hidden');
        $hidden->setInstructorNote('internal remark');
        $hidden->setNoteVisible(false);
        $visible = $this->question(11, 'Visible');
        $visible->setInstructorNote('remark for learners');
        $visible->setNoteVisible(true);
        $questions = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questions, [$hidden, $visible]);
        $answers = $this->createMock(AnswerMapper::class);
        $answers->method('findByQuestions')->willReturn([]);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),       // no exam to resume
            new FakeQueryBuilder(new FakeResult(), 0, 99),            // insert
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),       // no exam on the pool
        ]);

        $payload = $this->service($db, [42], $questions, $answers)->startSession(42, 'alice', null, 'training');

        $byId = array_column($payload['questions'], null, 'id');
        $this->assertArrayNotHasKey('instructor_note', $byId[10]);
        $this->assertStringNotContainsString('internal remark', (string)json_encode($payload));
        $this->assertSame('remark for learners', $byId[11]['instructor_note']);
    }

    /** Access withdrawn (membership or share removed): an open session takes no more answers. */
    public function testAnOpenSessionTakesNoBatchAfterThePoolAccessWasWithdrawn(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),       // no course gives access any more
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10])),
        ]);

        $this->expectExceptionMessage('Pool not found or no access');
        $this->service($db, [])->submitBatch(500, [['questionId' => 10, 'answerId' => 11]], 'alice');
    }

    public function testAnOpenSessionTakesNoSingleAnswerAfterThePoolAccessWasWithdrawn(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'single'])),
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => '1'])),
        ]);

        $this->expectExceptionMessage('Pool not found or no access');
        $this->service($db, [])->submitAnswer(500, 10, 11, 'alice');
    }

    public function testTheStatusLoadsNoLiveQuestionsAfterThePoolAccessWasWithdrawn(): void {
        $questions = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questions, [$this->question(10, 'Q')]);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session())),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
        ]);

        $this->expectExceptionMessage('Pool not found or no access');
        $this->service($db, [], $questions)->getSessionStatus(500, 'alice', null, true);
    }

    /** Without the live questions the status (and the past result) stays readable. */
    public function testTheStatusWithoutQuestionsStaysReadableAfterThePoolAccessWasWithdrawn(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->session('training', time() - 10, 1))),
        ]);

        $status = $this->service($db, [])->getSessionStatus(500, 'alice');

        $this->assertSame(1, $status['correct_answers']);
    }

    /**
     * Without a course id the required-pool lock of the user's courses still applies when the pool
     * is reachable only through them.
     */
    public function testATrainingStartWithoutCourseIdKeepsTheRequiredPoolLock(): void {
        $courses = $this->createMock(CourseService::class);
        $courses->method('getGatedCourseIdsForPool')->willReturn([]);
        $courses->method('isPoolLockedByRequiredPools')->with(42, 'alice')->willReturn(true);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])), // course access
        ]);

        $this->expectExceptionMessage('Required pools must be completed first');
        $this->service($db, [], null, null, $courses)->startSession(42, 'alice', null, 'training');
    }

    public function testTheOwnerIsNotAskedAboutTheRequiredPoolLock(): void {
        $courses = $this->createMock(CourseService::class);
        $courses->method('getGatedCourseIdsForPool')->willReturn([]);
        $courses->expects($this->never())->method('isPoolLockedByRequiredPools');
        $questions = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questions, []);

        $this->expectExceptionMessage('No questions in this pool');
        $this->service(new FakeDbConnection(), [42], $questions, null, $courses)->startSession(42, 'alice', null, 'training');
    }

    private function question(int $id, string $text): Question {
        $question = new Question();
        $question->setId($id);
        $question->setPoolId(42);
        $question->setUserId('alice');
        $question->setText($text);
        $question->setExplanation('');
        $question->setDifficulty('easy');
        $question->setQuestionType('single');
        return $question;
    }
}
