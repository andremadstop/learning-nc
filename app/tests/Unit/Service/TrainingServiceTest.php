<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Answer;
use OCA\Learning\Db\AnswerMapper;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Db\Question;
use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\TrainingService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\VideoProgressService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\NoteGeneratorService;
use OCA\Learning\Service\TelosService;
use OCA\Learning\Service\RichFeedbackService;
use OCA\Learning\Tests\Support\FakeCacheFactory;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCA\Learning\Tests\Support\QuestionPoolStub;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

#[AllowMockObjectsWithoutExpectations]
class TrainingServiceTest extends TestCase {
    use QuestionPoolStub;

    public function testStartSessionUsesRequestedPoolAndPersistsQuestionOrder(): void {
        $activeExamBuilder = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $insertBuilder = new FakeQueryBuilder(new FakeResult(), 0, 99);
        $db = new FakeDbConnection([$activeExamBuilder, $insertBuilder]);

        $questionMapper = $this->createMock(QuestionMapper::class);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $poolMapper = $this->createMock(PoolMapper::class);

        $questions = [
            $this->makeQuestion(10, 42, 'First'),
            $this->makeQuestion(11, 42, 'Second'),
        ];

        $this->stubQuestions($questionMapper, $questions);
        $answerMapper->method('findByQuestions')
            ->willReturnCallback(fn(array $ids): array => array_combine($ids, array_map(fn(int $questionId): array => [$this->makeAnswer($questionId * 10, $questionId, 'Answer')], $ids)));
        $poolMapper->expects($this->atLeastOnce())->method('find')->with(42, 'alice')->willReturn(new \OCA\Learning\Db\Pool());

        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            answerMapper: $answerMapper,
            poolMapper: $poolMapper
        );

        $payload = $service->startSession(42, 'alice', null, 'training');

        $this->assertSame(99, $payload['session_id']);
        $this->assertSame(2, $payload['total_questions']);
        $this->assertFalse($payload['resumed']);
        $this->assertEqualsCanonicalizing([10, 11], array_column($payload['questions'], 'id'));
        $this->assertSame(42, $insertBuilder->insertValues['pool_id']['value']);
        $this->assertSame('training', $insertBuilder->insertValues['mode']['value']);
        $this->assertSame(2, $insertBuilder->insertValues['total_questions']['value']);
    }

    public function testExamStartPayloadStripsExplanationsAndPbqSolutionConfig(): void {
        $activeExamBuilder = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $attemptLimitBuilder = new FakeQueryBuilder(FakeResult::fromFetchOne(0));
        $attemptNoBuilder = new FakeQueryBuilder(FakeResult::fromFetchOne(0));
        $closeTrainingBuilder = new FakeQueryBuilder(new FakeResult(), 1);
        $insertBuilder = new FakeQueryBuilder(new FakeResult(), 0, 99);
        $db = new FakeDbConnection([$activeExamBuilder, $attemptLimitBuilder, $attemptNoBuilder, $closeTrainingBuilder, $insertBuilder]);

        $question = $this->makeQuestion(10, 42, 'PBQ');
        $question->setQuestionType('pbq');
        $question->setPbqSubtype('placement');
        $question->setPbqConfig(json_encode([
            'instructions' => ['Place the devices'],
            'positions' => [
                ['id' => 'edge', 'label' => 'Edge', 'correct' => 'Firewall'],
            ],
            'device_options' => ['Firewall', 'Switch'],
        ]));
        $question->setExplanation('Never reveal during exam');
        $question->setInstructorNote('Instructor-only note');
        $question->setNoteVisible(true);
        $question->setExamKey('SY0-701');

        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [$question]);

        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->expects($this->atLeastOnce())->method('findByQuestions')
            ->with([10])
            ->willReturn([10 => [$this->makeAnswer(100, 10, 'Answer')]]);

        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->expects($this->atLeastOnce())->method('find')->with(42, 'alice')->willReturn(new \OCA\Learning\Db\Pool());

        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            answerMapper: $answerMapper,
            poolMapper: $poolMapper
        );

        $payload = $service->startSession(42, 'alice', null, 'exam');
        $questionPayload = $payload['questions'][0];

        $this->assertArrayNotHasKey('explanation', $questionPayload);
        $this->assertArrayNotHasKey('instructor_note', $questionPayload);
        $this->assertArrayNotHasKey('note_visible', $questionPayload);
        $this->assertArrayNotHasKey('exam_key', $questionPayload);
        $this->assertArrayNotHasKey('is_correct', $questionPayload['answers'][0]);
        $this->assertSame(['Place the devices'], $questionPayload['pbq_config']['instructions']);
        $this->assertSame('Edge', $questionPayload['pbq_config']['positions'][0]['label']);
        $this->assertArrayNotHasKey('correct', $questionPayload['pbq_config']['positions'][0]);
    }

    /**
     * The one answer row of an open question is its model answer. The exam start payload carried
     * it (only is_correct was removed), so the solution sat in the browser during the exam.
     */
    public function testExamStartPayloadCarriesNoModelAnswerOfAnOpenQuestion(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(new FakeResult(), 1),
            new FakeQueryBuilder(new FakeResult(), 0, 99),
        ]);
        $question = $this->makeQuestion(10, 42, 'Explain the port');
        $question->setQuestionType('open');
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [$question]);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')->willReturn([10 => [$this->makeAnswer(100, 10, 'SecretModelAnswer')]]);
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());

        $payload = $this->createService(db: $db, questionMapper: $questionMapper, answerMapper: $answerMapper, poolMapper: $poolMapper)
            ->startSession(42, 'alice', null, 'exam');

        $this->assertSame([], $payload['questions'][0]['answers']);
        $this->assertStringNotContainsString('SecretModelAnswer', (string)json_encode($payload));
    }

    /**
     * 2026-11 audit S04: cli and multi_panel PBQs are graded against
     * evaluation[].required_pattern. The exam start payload sent it, so the student could type
     * the expected command. evaluation is grading data only — no client component reads it.
     */
    public function testExamStartPayloadStripsCliEvaluation(): void {
        $activeExamBuilder = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $attemptLimitBuilder = new FakeQueryBuilder(FakeResult::fromFetchOne(0));
        $attemptNoBuilder = new FakeQueryBuilder(FakeResult::fromFetchOne(0));
        $closeTrainingBuilder = new FakeQueryBuilder(new FakeResult(), 1);
        $insertBuilder = new FakeQueryBuilder(new FakeResult(), 0, 99);
        $db = new FakeDbConnection([$activeExamBuilder, $attemptLimitBuilder, $attemptNoBuilder, $closeTrainingBuilder, $insertBuilder]);

        $question = $this->makeQuestion(10, 42, 'PBQ');
        $question->setQuestionType('pbq');
        $question->setPbqSubtype('cli');
        $question->setPbqConfig(json_encode([
            'terminals' => [['name' => 'Access Switch 1']],
            'evaluation' => [
                ['terminal' => 'Access Switch 1', 'required_pattern' => 'switchport access vlan 90', 'points' => 1, 'explanation' => 'Assign VLAN 90'],
            ],
        ]));

        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [$question]);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')->willReturn([]);
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());

        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            answerMapper: $answerMapper,
            poolMapper: $poolMapper
        );

        $config = $service->startSession(42, 'alice', null, 'exam')['questions'][0]['pbq_config'];

        $this->assertArrayNotHasKey('evaluation', $config);
        $this->assertStringNotContainsString('switchport access vlan 90', (string)json_encode($config));
        $this->assertSame('Access Switch 1', $config['terminals'][0]['name'], 'render config must survive');
    }

    /**
     * GitHub #35: a running counting exam is resumed only in the course context it was started in.
     * The DB driver hands course_id back as a string, so the fixture does too.
     */
    public function testExamStartResumesActiveExamInItsOwnCourse(): void {
        [$service, $db] = $this->buildActiveExamService('7');

        $payload = $service->startSession(42, 'alice', null, 'exam', null, null, 7);

        $this->assertSame(77, $payload['session_id']);
        $this->assertTrue($payload['resumed']);
        $this->assertSame(7, $payload['course_id']);
        $this->assertCount(1, $payload['questions']);
        $this->assertNoSessionWritten($db);
    }

    public function testExamStartResumesActiveExamOutsideAnyCourse(): void {
        [$service, $db] = $this->buildActiveExamService(null);

        $payload = $service->startSession(42, 'alice', null, 'exam');

        $this->assertSame(77, $payload['session_id']);
        $this->assertTrue($payload['resumed']);
        $this->assertNull($payload['course_id']);
        $this->assertNoSessionWritten($db);
    }

    /**
     * GitHub #35: the exam keeps the course_id it was started with. Resumed from another context
     * it counted for the wrong course (or none). It is refused there — and, as audit HIGH-11
     * requires, neither closed nor replaced by a new session: opening the pool elsewhere must not
     * end a running exam or use up an attempt.
     *
     * @return iterable<string, array{0: ?string, 1: ?int}>
     */
    public static function mismatchedCourseContexts(): iterable {
        yield 'started outside any course, resumed from a course' => [null, 7];
        yield 'started in another course sharing the pool' => ['8', 7];
        yield 'started in a course, resumed outside any course' => ['7', null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mismatchedCourseContexts')]
    public function testExamStartRefusesActiveExamFromAnotherCourseContext(?string $sessionCourseId, ?int $requestedCourseId): void {
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('getGatedCourseIdsForPool')->willReturn([]);
        $courseService->expects($this->never())->method('resolveCoursePoolContext');
        [$service, $db] = $this->buildActiveExamService($sessionCourseId, $courseService);

        try {
            $service->startSession(42, 'alice', null, 'exam', null, null, $requestedCourseId);
            $this->fail('an exam running in another course context must not be resumed here');
        } catch (\Exception $e) {
            $this->assertSame(TrainingService::EXAM_ACTIVE_IN_OTHER_CONTEXT, $e->getMessage());
        }
        $this->assertNoSessionWritten($db);
    }

    /**
     * GitHub #39 (B1): Training and the exam switched off in every course the learner reaches the
     * pool through are refused by the API too, before any session work; the tabs alone hid nothing.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('closedModes')]
    public function testAModeTheCoursesSwitchedOffIsRefused(string $mode, ?int $courseId): void {
        $courseAccess = new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1]));
        $db = new FakeDbConnection([$courseAccess]);
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('not the owner'));
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('getGatedCourseIdsForPool')->willReturn([]);
        $courseService->expects($this->once())->method('isPoolModeClosedByCourses')
            ->with(42, 'alice', $mode, $courseId)->willReturn(true);
        $courseService->expects($this->never())->method('resolveCoursePoolContext');

        $service = $this->createService(db: $db, poolMapper: $poolMapper, courseService: $courseService);
        try {
            $service->startSession(42, 'alice', null, $mode, null, null, $courseId);
            $this->fail('a mode the course switched off must not start');
        } catch (\OCA\Learning\Service\CourseModeClosedException $e) {
        }
        $this->assertCount(1, $db->issuedBuilders, 'no active-exam lookup and no session insert after the refusal');
    }

    public static function closedModes(): array {
        return [
            'training from the pool window' => ['training', null],
            'training in the course' => ['training', 7],
            'exam from the pool window' => ['exam', null],
        ];
    }

    /** GitHub #39: the owner of a pool reaches it without a course, the switches do not apply. */
    public function testTheOwnerIsNotAskedAboutCourseSwitches(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(new FakeResult(), 0, 99),
        ]);
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [$this->makeQuestion(10, 42, 'First')]);
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('getGatedCourseIdsForPool')->willReturn([]);
        $courseService->expects($this->never())->method('isPoolModeClosedByCourses');

        $service = $this->createService(db: $db, questionMapper: $questionMapper, poolMapper: $poolMapper, courseService: $courseService);
        $this->assertSame(99, $service->startSession(42, 'alice', null, 'training')['session_id']);
    }

    /**
     * @return array{0: TrainingService, 1: FakeDbConnection}
     */
    private function buildActiveExamService(?string $sessionCourseId, ?CourseService $courseService = null): array {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch([
                'id' => 77,
                'pool_id' => 42,
                'course_id' => $sessionCourseId,
                'user_id' => 'alice',
                'started_at' => time(),
                'total_questions' => 1,
                'correct_answers' => 0,
                'mode' => 'exam',
                'exam_kind' => null,
                'completed_at' => null,
                'time_limit_seconds' => 600,
                'attempt_no' => 1,
                'question_order_json' => '[10]',
            ])),
        ]);

        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [$this->makeQuestion(10, 42, 'Existing')]);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')->willReturnCallback(fn(array $ids): array => array_fill_keys($ids, [$this->makeAnswer(100, 10, 'Answer')]));
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->with(42, 'alice')->willReturn(new \OCA\Learning\Db\Pool());

        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            answerMapper: $answerMapper,
            poolMapper: $poolMapper,
            courseService: $courseService
        );
        return [$service, $db];
    }

    private function assertNoSessionWritten(FakeDbConnection $db): void {
        foreach ($db->issuedBuilders as $builder) {
            $this->assertFalse(
                $builder->table === 'learning_sessions' && in_array($builder->operation, ['insert', 'update'], true),
                'No broad auto-complete or new session insert may run for a running exam (audit HIGH-11).'
            );
        }
    }

    public function testExamBatchPbqCorrectAnswerIncrementsScoreWhileSuppressingFeedback(): void {
        $sessionBuilder = new FakeQueryBuilder(FakeResult::fromFetch([
            'id' => 9,
            'pool_id' => 42,
            'user_id' => 'alice',
            'started_at' => time(),
            'total_questions' => 1,
            'correct_answers' => 0,
            'mode' => 'exam',
            'completed_at' => null,
            'question_order_json' => '[10]',
        ]));
        $questionInPoolBuilder = new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10]));
        $duplicateBuilder = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $questionTypeBuilder = new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'pbq']));
        $pbqConfigBuilder = new FakeQueryBuilder(FakeResult::fromFetch([
            'pbq_subtype' => 'dropdown',
            'pbq_config' => json_encode([
                'questions' => [
                    ['id' => 'q1', 'label' => 'Port', 'correct' => '443'],
                ],
            ]),
        ]));
        $answerInsertBuilder = new FakeQueryBuilder(new FakeResult(), 1);
        $db = new FakeDbConnection([
            $sessionBuilder,
            $questionInPoolBuilder,
            $duplicateBuilder,
            $questionTypeBuilder,
            $pbqConfigBuilder,
            $answerInsertBuilder,
        ]);

        $service = $this->createService(db: $db);

        $result = $service->submitBatch(9, [[
            'questionId' => 10,
            'pbqAnswers' => ['q1' => '443'],
        ]], 'alice');

        $this->assertSame([[
            'questionId' => 10,
            'recorded' => true,
            'suppressed' => true,
        ]], $result);
        $this->assertCount(1, $db->executedStatements);
        $this->assertStringContainsString('correct_answers = correct_answers + 1', $db->executedStatements[0]['sql']);
        $this->assertSame(['id' => 9], $db->executedStatements[0]['params']);
    }

    /**
     * A resumed exam restores the stored answers. A PBQ row stores an object
     * ({pbq, answers, points, max_points}); it was flattened into an integer list and read by the
     * client as multiple-choice IDs, so the PBQ answer was lost on resume.
     */
    public function testResumeMapReturnsAPbqAnswerAsPbqObject(): void {
        $rows = new FakeQueryBuilder(new FakeResult([
            ['question_id' => 10, 'answer_id' => null, 'answer_ids' => json_encode(['pbq' => true, 'answers' => ['q1' => '443'], 'points' => 1, 'max_points' => 1])],
            ['question_id' => 11, 'answer_id' => null, 'answer_ids' => json_encode([3, 4])],
            ['question_id' => 12, 'answer_id' => 7, 'answer_ids' => null],
        ]));
        $service = $this->createService(db: new FakeDbConnection([$rows]));

        $method = new \ReflectionMethod(TrainingService::class, 'getSessionUserAnswersMap');
        $map = $method->invoke($service, 9);

        $this->assertSame(['pbq' => true, 'answers' => ['q1' => '443']], $map[10]);
        $this->assertSame([3, 4], $map[11]);
        $this->assertSame(7, $map[12]);
    }

    private function timedExamSession(int $secondsPastDeadline): array {
        return [
            'id' => 9,
            'pool_id' => 42,
            'user_id' => 'alice',
            'started_at' => time() - 600 - $secondsPastDeadline,
            'time_limit_seconds' => 600,
            'total_questions' => 1,
            'correct_answers' => 0,
            'mode' => 'exam',
            'completed_at' => null,
            'attempt_no' => 1,
            'question_order_json' => '[10]',
        ];
    }

    private function assertNoSessionClosed(FakeDbConnection $db): void {
        foreach ($db->issuedBuilders as $builder) {
            $this->assertFalse(
                $builder->table === 'learning_sessions' && $builder->operation === 'update' && array_key_exists('completed_at', $builder->setCalls),
                'the session must not be closed inside the grace period'
            );
        }
    }

    /**
     * 2026-11 audit H4: the exam client sends all answers in one batch when the timer runs out.
     * That request reaches the server after the deadline (interval jitter, latency, clock skew);
     * it was refused with "Exam timed out" and the learner scored 0 %. Inside the grace period
     * the batch must be recorded and the session must stay open for complete().
     */
    public function testExamBatchOneSecondAfterDeadlineIsStillRecorded(): void {
        $sessionBuilder = new FakeQueryBuilder(FakeResult::fromFetch($this->timedExamSession(1)));
        $questionInPoolBuilder = new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10]));
        $duplicateBuilder = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $questionTypeBuilder = new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'pbq']));
        $pbqConfigBuilder = new FakeQueryBuilder(FakeResult::fromFetch([
            'pbq_subtype' => 'dropdown',
            'pbq_config' => json_encode(['questions' => [['id' => 'q1', 'label' => 'Port', 'correct' => '443']]]),
        ]));
        $answerInsertBuilder = new FakeQueryBuilder(new FakeResult(), 1);
        $db = new FakeDbConnection([
            $sessionBuilder,
            $questionInPoolBuilder,
            $duplicateBuilder,
            $questionTypeBuilder,
            $pbqConfigBuilder,
            $answerInsertBuilder,
        ]);
        $service = $this->createService(db: $db);

        $result = $service->submitBatch(9, [['questionId' => 10, 'pbqAnswers' => ['q1' => '443']]], 'alice');

        $this->assertSame([['questionId' => 10, 'recorded' => true, 'suppressed' => true]], $result);
        $this->assertSame('learning_user_answers', $answerInsertBuilder->table);
        $this->assertSame('insert', $answerInsertBuilder->operation);
        $this->assertStringContainsString('correct_answers = correct_answers + 1', $db->executedStatements[0]['sql']);
        $this->assertNoSessionClosed($db);
    }

    /**
     * Past the grace period the batch is refused, nothing is saved and the session is closed.
     */
    public function testExamBatchAfterGracePeriodIsRefusedAndClosesTheSession(): void {
        $closeBuilder = new FakeQueryBuilder(new FakeResult(), 1);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->timedExamSession(31))),
            $closeBuilder,
        ]);
        $service = $this->createService(db: $db);

        try {
            $service->submitBatch(9, [['questionId' => 10, 'pbqAnswers' => ['q1' => '443']]], 'alice');
            $this->fail('a batch after the grace period must be refused');
        } catch (\Exception $e) {
            $this->assertSame('Exam timed out', $e->getMessage());
        }
        $this->assertSame('update', $closeBuilder->operation);
        $this->assertSame('learning_sessions', $closeBuilder->table);
        $this->assertArrayHasKey('completed_at', $closeBuilder->setCalls);
        foreach ($db->issuedBuilders as $builder) {
            $this->assertNotSame('learning_user_answers', $builder->table, 'no answer may be stored');
        }
        $this->assertSame([], $db->executedStatements);
    }

    /**
     * The grace period only lets the last batch in. A start inside it must neither resume the
     * expired exam (handing its questions out again) nor close it under the in-flight batch.
     */
    public function testExamStartInsideGracePeriodNeitherResumesNorCloses(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->timedExamSession(5))),
        ]);
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [$this->makeQuestion(10, 42, 'Existing')]);
        $service = $this->createService(db: $db, questionMapper: $questionMapper, poolMapper: $poolMapper);

        try {
            $service->startSession(42, 'alice', null, 'exam');
            $this->fail('a start inside the grace period must be refused');
        } catch (\Exception $e) {
            $this->assertSame('Exam timed out', $e->getMessage());
        }
        foreach ($db->issuedBuilders as $builder) {
            $this->assertFalse(
                $builder->table === 'learning_sessions' && in_array($builder->operation, ['insert', 'update'], true),
                'no new session and no close inside the grace period'
            );
        }
    }

    /**
     * VIDEO-03: on a gated course whose required video is incomplete, startSession() must throw
     * ForbiddenException (→ 403) and NEVER reach resolveCoursePoolContext / the session insert.
     */
    public function testStartSessionThrowsWhenVideoGateEnabledAndIncomplete(): void {
        $activeExamBuilder = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $db = new FakeDbConnection([$activeExamBuilder]);

        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->expects($this->atLeastOnce())->method('find')->with(42, 'alice')->willReturn(new \OCA\Learning\Db\Pool());

        $courseService = $this->createMock(CourseService::class);
        // Unified gate: derived from the pool→enrolled-gated-course lookup (course 7 gates pool 42).
        $courseService->expects($this->atLeastOnce())->method('getGatedCourseIdsForPool')->with(42, 'alice')->willReturn([7]);
        // The gate is BEFORE any session work — resolveCoursePoolContext must never be reached.
        $courseService->expects($this->never())->method('resolveCoursePoolContext');

        $videoProgressService = $this->createMock(VideoProgressService::class);
        $videoProgressService->expects($this->once())
            ->method('assertCourseVideosComplete')
            ->with(7, 'alice')
            ->willThrowException(new ForbiddenException('Required video/material not completed'));

        $service = $this->createService(
            db: $db,
            poolMapper: $poolMapper,
            courseService: $courseService,
            videoProgressService: $videoProgressService
        );

        $this->expectException(ForbiddenException::class);
        $service->startSession(42, 'alice', null, 'exam', null, null, 7);
    }

    /**
     * CODEX BLOCKER (gate bypass): starting a gated course's pool with courseId OMITTED must STILL
     * enforce the gate. The pool (42) belongs to gated course 7 (getGatedCourseIdsForPool), so even
     * though the client passes courseId=null, assertCourseVideosComplete(7) runs and throws.
     */
    public function testStartSessionGateCannotBeBypassedByOmittingCourseId(): void {
        $activeExamBuilder = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $db = new FakeDbConnection([$activeExamBuilder]);

        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->expects($this->atLeastOnce())->method('find')->with(42, 'alice')->willReturn(new \OCA\Learning\Db\Pool());

        $courseService = $this->createMock(CourseService::class);
        // courseId is null; the pool→gated-course reverse lookup is what closes the bypass.
        $courseService->expects($this->atLeastOnce())->method('getGatedCourseIdsForPool')->with(42, 'alice')->willReturn([7]);

        $videoProgressService = $this->createMock(VideoProgressService::class);
        $videoProgressService->expects($this->once())
            ->method('assertCourseVideosComplete')
            ->with(7, 'alice')
            ->willThrowException(new ForbiddenException('Required video/material not completed'));

        $service = $this->createService(
            db: $db,
            poolMapper: $poolMapper,
            courseService: $courseService,
            videoProgressService: $videoProgressService
        );

        $this->expectException(ForbiddenException::class);
        $service->startSession(42, 'alice', null, 'exam'); // NOTE: courseId omitted → still gated
    }

    /**
     * VIDEO-03: when the course gate is turned OFF, the completion assertion must never be invoked —
     * the gate engages solely on the instructor-set video_gate_enabled flag — and startSession proceeds.
     */
    public function testStartSessionSkipsGateWhenDisabled(): void {
        $service = $this->buildGatedCourseService(
            gateEnabled: false,
            expectAssertion: false,
            insertBuilder: $insertBuilder,
            expectGateLookup: false
        );

        $payload = $service->startSession(42, 'alice', null, 'training', null, null, 7);

        $this->assertSame(99, $payload['session_id']);
        $this->assertSame(7, $insertBuilder->insertValues['course_id']['value']);
    }

    /**
     * GitHub #35 (B4): the required-content gate locks the counting exam only ("Exam only after all
     * required content is completed"). Training on a gated course starts although the content is
     * not completed: the gate is not even consulted. It used to lock every session start.
     */
    public function testTrainingOnAGatedCourseIsNotLocked(): void {
        $service = $this->buildGatedCourseService(
            gateEnabled: true,
            expectAssertion: false,
            insertBuilder: $insertBuilder,
            expectGateLookup: false
        );

        $payload = $service->startSession(42, 'alice', null, 'training', null, null, 7);

        $this->assertSame(99, $payload['session_id']);
        $this->assertSame(2, $payload['total_questions']);
    }

    /**
     * GitHub #35 (B4): with the gate on and every required content done, the counting exam starts.
     * The gate is consulted for exactly the gated course and the session is inserted. (Regression
     * guard: the only "gate satisfied" test ran with Training before the gate became exam-only.)
     */
    public function testCountingExamStartsWhenTheRequiredContentIsDone(): void {
        $questions = [];
        for ($i = 1; $i <= 50; $i++) {
            $questions[] = $this->makeQuestion(300 + $i, 42, 'Q' . $i);
        }
        $videoProgressService = $this->createMock(VideoProgressService::class);
        $videoProgressService->expects($this->once())->method('assertCourseVideosComplete')->with(7, 'alice');
        [$service, $db] = $this->buildCourseExamService($questions, gatedCourseIds: [7], videoProgressService: $videoProgressService);

        $payload = $service->startSession(42, 'alice', 45, 'exam', 3600, null, 7);

        $insert = $this->findInsertBuilder($db);
        $this->assertSame('exam', $insert->insertValues['mode']['value']);
        $this->assertSame(7, $insert->insertValues['course_id']['value']);
        $this->assertSame(99, $payload['session_id']);
    }

    /** A VideoProgressService whose gate would refuse; it must not even be asked. */
    private function refusingGateNeverAsked(): VideoProgressService {
        $videoProgressService = $this->createMock(VideoProgressService::class);
        $videoProgressService->expects($this->never())->method('assertCourseVideosComplete')
            ->willThrowException(new ForbiddenException('Required video/material not completed'));
        return $videoProgressService;
    }

    /**
     * Shared harness for the gate-disabled and gate-satisfied course paths: a course (id 7) on pool 42
     * that resolves to two questions and inserts a session with generated id 99.
     */
    private function buildGatedCourseService(bool $gateEnabled, bool $expectAssertion, &$insertBuilder, bool $expectGateLookup = true): TrainingService {
        $activeExamBuilder = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $insertBuilder = new FakeQueryBuilder(new FakeResult(), 0, 99);
        $db = new FakeDbConnection([$activeExamBuilder, $insertBuilder]);

        $questions = [
            $this->makeQuestion(10, 42, 'First'),
            $this->makeQuestion(11, 42, 'Second'),
        ];

        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, $questions);

        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')
            ->willReturnCallback(fn(array $ids): array => array_combine($ids, array_map(fn(int $questionId): array => [$this->makeAnswer($questionId * 10, $questionId, 'Answer')], $ids)));

        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->expects($this->atLeastOnce())->method('find')->with(42, 'alice')->willReturn(new \OCA\Learning\Db\Pool());

        $courseService = $this->createMock(CourseService::class);
        // The gate is derived purely from the pool→enrolled-gated-course lookup (unified after Codex
        // re-review): a gated pool returns [7], an ungated one returns [].
        $courseService->expects($expectGateLookup ? $this->atLeastOnce() : $this->never())->method('getGatedCourseIdsForPool')->with(42, 'alice')->willReturn($gateEnabled ? [7] : []);
        $courseService->expects($this->atLeastOnce())->method('resolveCoursePoolContext')
            ->with(7, 42, 'alice')
            ->willReturn(['question_ids' => [10, 11]]);

        $videoProgressService = $this->createMock(VideoProgressService::class);
        $videoProgressService->expects($expectAssertion ? $this->once() : $this->never())
            ->method('assertCourseVideosComplete');

        return $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            answerMapper: $answerMapper,
            poolMapper: $poolMapper,
            courseService: $courseService,
            videoProgressService: $videoProgressService
        );
    }

    /**
     * GitHub #35: an exam started from a course counts towards the certificate, so the client may
     * not shrink it. limit=1 with a type filter used to give a one-question exam (one correct
     * answer = 100 % = certificate). The server ignores the type filter and uses at least
     * COURSE_EXAM_MIN_QUESTIONS questions, or every eligible one when the pool has fewer.
     */
    public function testCourseExamIgnoresClientLimitAndTypeFilterBelowMinimum(): void {
        $questions = [];
        for ($i = 1; $i <= 30; $i++) {
            $q = $this->makeQuestion(100 + $i, 42, 'Q' . $i);
            $q->setQuestionType($i <= 20 ? 'single' : 'multi');
            $questions[] = $q;
        }
        [$service, $db] = $this->buildCourseExamService($questions);

        $payload = $service->startSession(42, 'alice', 1, 'exam', 3600, null, 7, 'single');

        $insert = $this->findInsertBuilder($db);
        $this->assertSame(30, $insert->insertValues['total_questions']['value'], 'all 30 eligible questions, not 1 and not only the 20 single-choice ones');
        $this->assertSame(30, $payload['total_questions']);
        $this->assertSame(7, $insert->insertValues['course_id']['value']);
    }

    public function testCourseExamRaisesSmallLimitToMinimum(): void {
        $questions = [];
        for ($i = 1; $i <= 60; $i++) {
            $questions[] = $this->makeQuestion(200 + $i, 42, 'Q' . $i);
        }
        [$service, $db] = $this->buildCourseExamService($questions);

        $service->startSession(42, 'alice', 1, 'exam', 3600, null, 7);

        $this->assertSame(TrainingService::COURSE_EXAM_MIN_QUESTIONS, $this->findInsertBuilder($db)->insertValues['total_questions']['value']);
    }

    public function testCourseExamKeepsLargerClientLimit(): void {
        $questions = [];
        for ($i = 1; $i <= 120; $i++) {
            $questions[] = $this->makeQuestion(400 + $i, 42, 'Q' . $i);
        }
        [$service, $db] = $this->buildCourseExamService($questions);

        $service->startSession(42, 'alice', 90, 'exam', 5400, null, 7);

        $this->assertSame(90, $this->findInsertBuilder($db)->insertValues['total_questions']['value']);
    }

    /**
     * GitHub #47: the course sets the exam's question count and time limit (pool rule, else course
     * default). The server uses them and ignores the client's limit and time, including the
     * minimum of 45, which only guards against a client-chosen size.
     */
    public function testCourseExamUsesConfiguredScopeAndIgnoresClientValues(): void {
        $questions = [];
        for ($i = 1; $i <= 60; $i++) {
            $questions[] = $this->makeQuestion(500 + $i, 42, 'Q' . $i);
        }
        [$service, $db] = $this->buildCourseExamService($questions, true, ['questions' => 12, 'minutes' => 25]);

        $payload = $service->startSession(42, 'alice', 1, 'exam', 60, null, 7);

        $insert = $this->findInsertBuilder($db);
        $this->assertSame(12, $insert->insertValues['total_questions']['value'], 'the configured 12, not the client 1 and not the minimum 45');
        $this->assertSame(25 * 60, $insert->insertValues['time_limit_seconds']['value'], 'the configured 25 minutes, not the client 60 seconds');
        $this->assertSame(12, $payload['total_questions']);
        $order = json_decode($insert->insertValues['question_order_json']['value'], true);
        $this->assertCount(12, array_unique($order), 'twelve different questions');
    }

    /** A configured time limit above the 120 minutes the server grants a client is kept. */
    public function testCourseExamKeepsConfiguredTimeAboveClientMaximum(): void {
        $questions = [];
        for ($i = 1; $i <= 10; $i++) {
            $questions[] = $this->makeQuestion(600 + $i, 42, 'Q' . $i);
        }
        [$service, $db] = $this->buildCourseExamService($questions, true, ['questions' => null, 'minutes' => 180]);

        $service->startSession(42, 'alice', 10, 'exam', 600, null, 7);

        $insert = $this->findInsertBuilder($db);
        $this->assertSame(180 * 60, $insert->insertValues['time_limit_seconds']['value']);
        $this->assertSame(10, $insert->insertValues['total_questions']['value'], 'no configured count: the old rule applies');
    }

    /** A configured count larger than the eligible questions uses every eligible one. */
    public function testCourseExamConfiguredCountAboveEligibleUsesAll(): void {
        $questions = [];
        for ($i = 1; $i <= 8; $i++) {
            $questions[] = $this->makeQuestion(700 + $i, 42, 'Q' . $i);
        }
        [$service, $db] = $this->buildCourseExamService($questions, true, ['questions' => 20, 'minutes' => null]);

        $service->startSession(42, 'alice', null, 'exam', 900, null, 7);

        $insert = $this->findInsertBuilder($db);
        $this->assertSame(8, $insert->insertValues['total_questions']['value']);
        $this->assertSame(12 * 60, $insert->insertValues['time_limit_seconds']['value'], 'no configured time: 90 s per drawn question, not the client value');
    }

    /**
     * Review of #47: with a configured count and no configured minutes the server computes the time
     * from the questions drawn by the card's rule (90 s each, whole minutes, at most
     * ExamScope::MAX_MINUTES) and ignores the client: before, 200 questions got the client's value
     * capped at 7200 s (36 s each), and the client could pick any time up to that cap.
     */
    public function testCourseExamWithConfiguredCountComputesTheTimeFromTheDrawnQuestions(): void {
        $questions = [];
        for ($i = 1; $i <= 300; $i++) {
            $questions[] = $this->makeQuestion(800 + $i, 42, 'Q' . $i);
        }
        [$service, $db] = $this->buildCourseExamService($questions, true, ['questions' => 200, 'minutes' => null]);
        $service->startSession(42, 'alice', null, 'exam', 60, null, 7);
        $this->assertSame(200 * 90, $this->findInsertBuilder($db)->insertValues['time_limit_seconds']['value'], '300 min, not the client 60 s and not 7200');

        [$service, $db] = $this->buildCourseExamService(array_slice($questions, 0, 12), true, ['questions' => 12, 'minutes' => null]);
        $service->startSession(42, 'alice', null, 'exam', 36000, null, 7);
        $this->assertSame(18 * 60, $this->findInsertBuilder($db)->insertValues['time_limit_seconds']['value'], 'a learner cannot stretch the exam');

        [$service, $db] = $this->buildCourseExamService(array_slice($questions, 0, 10), true, ['questions' => null, 'minutes' => null]);
        $service->startSession(42, 'alice', null, 'exam', 18000, null, 7);
        $this->assertSame(7200, $this->findInsertBuilder($db)->insertValues['time_limit_seconds']['value'], 'nothing configured: the client value within the old 120-minute cap');
    }

    /** PBQs are otherwise always all included; a configured count is never exceeded by them. */
    public function testCourseExamConfiguredCountCapsPbqs(): void {
        $questions = [];
        for ($i = 1; $i <= 6; $i++) {
            $q = $this->makeQuestion(800 + $i, 42, 'P' . $i);
            $q->setQuestionType('pbq');
            $questions[] = $q;
        }
        for ($i = 1; $i <= 6; $i++) {
            $questions[] = $this->makeQuestion(900 + $i, 42, 'Q' . $i);
        }
        [$service, $db] = $this->buildCourseExamService($questions, true, ['questions' => 4, 'minutes' => 10]);

        $service->startSession(42, 'alice', null, 'exam', null, null, 7);

        $this->assertSame(4, $this->findInsertBuilder($db)->insertValues['total_questions']['value']);
    }

    /** Exams outside a course never count towards a certificate; their size stays the client's. */
    public function testPoolExamWithoutCourseKeepsClientLimit(): void {
        $questions = [];
        for ($i = 1; $i <= 60; $i++) {
            $questions[] = $this->makeQuestion(300 + $i, 42, 'Q' . $i);
        }
        [$service, $db] = $this->buildCourseExamService($questions, false);

        $service->startSession(42, 'alice', 5, 'exam', 600);

        $this->assertSame(5, $this->findInsertBuilder($db)->insertValues['total_questions']['value']);
    }

    /**
     * GitHub #47: the attempt limit, the cooldown and the attempt number were counted per pool over
     * every context. A try in the pool window (no course, never counts) or in another course sharing
     * the pool used up the course exam's daily attempts and started its cooldown, so the learner was
     * refused the counting exam with "Exam cooldown active". Each of the three queries is now scoped
     * to the context the exam starts in.
     */
    public function testCourseExamCountsAttemptsAndCooldownOnlyInItsCourse(): void {
        [$service, $db] = $this->buildExamPolicyService(true);

        $service->startSession(42, 'alice', 30, 'exam', 3600, null, 7);

        $policyQueries = array_slice($db->issuedBuilders, 1, 3);
        $this->assertCount(3, $policyQueries, '24 h count, cooldown lookup, attempt number');
        foreach ($policyQueries as $i => $builder) {
            $this->assertSame('learning_sessions', $builder->from['table'] ?? null, 'query ' . $i);
            $this->assertContains(
                ['type' => 'eq', 'left' => 'course_id', 'right' => ['value' => 7, 'type' => IQueryBuilder::PARAM_INT]],
                $builder->andWhereCalls,
                'policy query ' . $i . ' must count only exams of course 7'
            );
            $this->assertNotContains(['type' => 'isNull', 'field' => 'course_id'], $builder->andWhereCalls);
        }
        $this->assertSame(7, $this->findInsertBuilder($db)->insertValues['course_id']['value']);
    }

    /** The pool window counts only its own tries: a course exam never sets off its cooldown either. */
    public function testPoolWindowExamCountsAttemptsAndCooldownOnlyInThePoolWindow(): void {
        [$service, $db] = $this->buildExamPolicyService(false);

        $service->startSession(42, 'alice', 5, 'exam', 600);

        $policyQueries = array_slice($db->issuedBuilders, 1, 3);
        $this->assertCount(3, $policyQueries);
        foreach ($policyQueries as $i => $builder) {
            $this->assertContains(['type' => 'isNull', 'field' => 'course_id'], $builder->andWhereCalls, 'policy query ' . $i);
            foreach ($builder->andWhereCalls as $condition) {
                $this->assertFalse(($condition['left'] ?? null) === 'course_id', 'no course filter in the pool window');
            }
        }
    }

    /**
     * The anti-oracle guards stay pool-wide: an exam in any context still closes the open training
     * sessions of the pool, whatever course they were started from.
     */
    public function testCourseExamStillClosesTrainingSessionsOfThePoolInEveryContext(): void {
        [$service, $db] = $this->buildExamPolicyService(true);

        $service->startSession(42, 'alice', 30, 'exam', 3600, null, 7);

        $updates = array_values(array_filter($db->issuedBuilders, static fn($b): bool => $b->operation === 'update'));
        $this->assertCount(1, $updates);
        foreach ($updates[0]->andWhereCalls as $condition) {
            $this->assertNotSame('course_id', $condition['left'] ?? ($condition['field'] ?? null));
        }
    }

    /** @return array{0: TrainingService, 1: FakeDbConnection} */
    private function buildExamPolicyService(bool $fromCourse): array {
        $questions = [];
        for ($i = 1; $i <= 30; $i++) {
            $questions[] = $this->makeQuestion(500 + $i, 42, 'Q' . $i);
        }
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),      // active exam lookup
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),       // attempts in the last 24 h
            new FakeQueryBuilder(FakeResult::fromFetchOne(false)),   // cooldown: last start
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),       // attempt number
            new FakeQueryBuilder(new FakeResult(), 0),               // close open training sessions
            new FakeQueryBuilder(new FakeResult(), 0, 99),           // insert
        ]);
        $ids = array_map(static fn(Question $q): int => (int)$q->getId(), $questions);
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, $questions);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')
            ->willReturnCallback(fn(array $qids): array => array_combine($qids, array_map(fn(int $questionId): array => [$this->makeAnswer($questionId * 10, $questionId, 'Answer')], $qids)));
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('getGatedCourseIdsForPool')->willReturn([]);
        if ($fromCourse) {
            $courseService->method('resolveCoursePoolContext')->willReturn(['question_ids' => $ids]);
        }
        // A real cooldown: with the default mock (cooldown 0) the cooldown query never runs.
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturn('');
        $config->method('getAppValue')->willReturnCallback(static fn(string $app, string $key, string $default = ''): string => match ($key) {
            'exam_attempt_limit_per_day' => '5',
            'exam_attempt_cooldown_minutes' => '10',
            default => $default,
        });

        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            answerMapper: $answerMapper,
            poolMapper: $poolMapper,
            courseService: $courseService,
            config: $config,
        );
        return [$service, $db];
    }

    /**
     * @param Question[] $questions
     * @return array{0: TrainingService, 1: FakeDbConnection}
     */
    private function buildCourseExamService(array $questions, bool $fromCourse = true, ?array $examScope = null, array $gatedCourseIds = [], ?VideoProgressService $videoProgressService = null): array {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),      // active exam lookup
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),       // attempts in the last 24 h
            // (no cooldown lookup: the mocked IConfig yields cooldown 0)
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),       // attempt number
            new FakeQueryBuilder(new FakeResult(), 0),               // close open training sessions
            new FakeQueryBuilder(new FakeResult(), 0, 99),           // insert
        ]);
        $ids = array_map(static fn(Question $q): int => (int)$q->getId(), $questions);

        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, $questions);

        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')
            ->willReturnCallback(fn(array $ids): array => array_combine($ids, array_map(fn(int $questionId): array => [$this->makeAnswer($questionId * 10, $questionId, 'Answer')], $ids)));

        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());

        $courseService = $this->createMock(CourseService::class);
        $courseService->method('getGatedCourseIdsForPool')->willReturn($gatedCourseIds);
        if ($fromCourse) {
            $context = ['question_ids' => $ids];
            if ($examScope !== null) {
                $context['exam_scope'] = $examScope;
            }
            $courseService->expects($this->once())->method('resolveCoursePoolContext')
                ->with(7, 42, 'alice')
                ->willReturn($context);
        }

        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            answerMapper: $answerMapper,
            poolMapper: $poolMapper,
            courseService: $courseService,
            videoProgressService: $videoProgressService,
        );
        return [$service, $db];
    }

    private function findInsertBuilder(FakeDbConnection $db): FakeQueryBuilder {
        foreach ($db->issuedBuilders as $builder) {
            if (isset($builder->insertValues['total_questions'])) {
                return $builder;
            }
        }
        $this->fail('no session insert was issued');
    }

    public function testCompleteSessionAwardsXpUpdatesCacheAndMergesBadges(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch([
                'id' => 9,
                'pool_id' => 42,
                'user_id' => 'alice',
                'started_at' => 100,
                'total_questions' => 4,
                'correct_answers' => 3,
                'mode' => 'training',
                'completed_at' => null,
            ])),
            new FakeQueryBuilder(new FakeResult(), 1),
            new FakeQueryBuilder(FakeResult::fromFetch([
                'id' => 9,
                'pool_id' => 42,
                'user_id' => 'alice',
                'started_at' => 100,
                'total_questions' => 4,
                'correct_answers' => 3,
                'mode' => 'training',
                'completed_at' => 200,
            ])),
            new FakeQueryBuilder(FakeResult::fromFetch(['avg_pct' => 50])),
        ]);

        $badgeService = $this->createMock(BadgeService::class);
        $streakService = $this->createMock(StreakService::class);
        $xpService = $this->createMock(XpService::class);
        $cacheFactory = new FakeCacheFactory();

        $badgeService->expects($this->exactly(2))
            ->method('checkAndAward')
            ->willReturnOnConsecutiveCalls(
                [['badge_id' => 'session']],
                [['badge_id' => 'streak']]
            );
        $streakService->expects($this->once())
            ->method('getStreak')
            ->with('alice', true)
            ->willReturn(['current_streak' => 3]);
        $xpService->expects($this->exactly(2))
            ->method('calculateXp')
            ->with('alice')
            ->willReturnOnConsecutiveCalls(['level' => 1], ['level' => 2]);
        $xpService->expects($this->once())
            ->method('calculateSessionXp')
            ->with(
                [
                    'mode' => 'training',
                    'total_questions' => 4,
                    'correct_answers' => 3,
                    'completed_at' => 200,
                    'started_at' => 100,
                    'time_limit_seconds' => 0,
                ],
                3
            )
            ->willReturn(35);
        $xpService->expects($this->once())
            ->method('incrementSessionXp')
            ->with('alice', 35, 3);

        $service = $this->createService(
            db: $db,
            badgeService: $badgeService,
            streakService: $streakService,
            xpService: $xpService,
            cacheFactory: $cacheFactory
        );

        $result = $service->completeSession(9, 'alice');

        $this->assertSame(75.0, $result['score_percentage']);
        $this->assertSame(35, $result['xp_earned']);
        $this->assertSame(1, $result['level_before']);
        $this->assertSame(2, $result['level_after']);
        $this->assertSame(50.0, $result['average_accuracy']);
        $this->assertTrue($result['is_personal_best']);
        $this->assertSame(25.0, $result['improvement']);
        $this->assertSame(
            [['badge_id' => 'session'], ['badge_id' => 'streak']],
            $result['newly_earned_badges']
        );
        $this->assertSame(['user_state_alice'], $cacheFactory->cache->removedKeys);
    }

    /**
     * Tester finding 216: a skipped question leaves no answer row. The completion counts the rows
     * when nothing was right, so XpService can tell "all skipped" from "all wrong"; an exam is
     * not looked at.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noCorrectAnswerProvider')]
    public function testCompleteSessionPassesTheNumberOfAnswersWhenNothingWasRight(string $mode, int $answers, ?int $expected): void {
        $session = ['id' => 9, 'pool_id' => 42, 'course_id' => null, 'user_id' => 'alice', 'started_at' => 100,
            'total_questions' => 4, 'correct_answers' => 0, 'mode' => $mode, 'exam_kind' => null, 'completed_at' => null];
        $builders = [
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            new FakeQueryBuilder(new FakeResult(), 1),
            new FakeQueryBuilder(FakeResult::fromFetch(['completed_at' => 200] + $session)),
        ];
        if ($expected !== null) {
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetch(['cnt' => $answers]));
        }
        $streakService = $this->createMock(StreakService::class);
        $streakService->method('getStreak')->willReturn(['current_streak' => 0]);
        $xpService = $this->createMock(XpService::class);
        $xpService->method('calculateXp')->willReturn(['level' => 1]);
        $xpService->expects($this->once())
            ->method('calculateSessionXp')
            ->with($this->callback(static fn (array $data): bool => ($data['answered_questions'] ?? null) === $expected))
            ->willReturn(0);

        $notes = $this->createMock(NoteGeneratorService::class);
        $notes->method('generateSummary')->willReturn(['path' => '/note.md']);
        $this->createService(db: new FakeDbConnection($builders), streakService: $streakService, xpService: $xpService, noteGeneratorService: $notes)
            ->completeSession(9, 'alice');
    }

    /** @return array<string, array{string, int, ?int}> */
    public static function noCorrectAnswerProvider(): array {
        return [
            'training, all skipped' => ['training', 0, 0],
            'training, all wrong' => ['training', 4, 4],
            'exam' => ['exam', 0, null],
        ];
    }

    // ── Codeberg #9: per-course practice exams ────────────────────────────────────────────────

    private function practiceCourse(bool $enabled = true, int $questions = 3, int $minutes = 0, int $pass = 75): \OCA\Learning\Db\Course {
        $course = new \OCA\Learning\Db\Course();
        $course->setId(7);
        $course->setPracticeEnabled($enabled);
        $course->setPracticeQuestions($questions);
        $course->setPracticeMinutes($minutes);
        $course->setPracticePassPercent($pass);
        return $course;
    }

    /** @param int[] $questionIds @param int[] $poolIds */
    private function practiceCourseService(\OCA\Learning\Db\Course $course, array $questionIds, array $poolIds, bool $requiredOnly = false, array $gatedCourseIds = []): CourseService {
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('getGatedCourseIdsForPool')->willReturn($gatedCourseIds);
        $courseService->method('resolveCoursePracticeContext')->willReturn([
            'course' => $course,
            'is_instructor' => false,
            'question_ids' => $questionIds,
            'pool_ids' => $poolIds,
            'required_only' => $requiredOnly,
        ]);
        return $courseService;
    }

    /**
     * The draw spans every pool of the course, takes exactly the configured count, and the
     * session is marked practice with the threshold stored at start. 0 minutes = no time limit.
     * The payload must carry questions from BOTH pools: loading by the session's pool_id alone
     * silently dropped every question from the other pools.
     */
    public function testPracticeExamDrawsAcrossPoolsAndMarksSession(): void {
        $pool42 = [$this->makeQuestion(10, 42, 'A1'), $this->makeQuestion(11, 42, 'A2')];
        $pool43 = [$this->makeQuestion(20, 43, 'B1'), $this->makeQuestion(21, 43, 'B2')];
        $all = array_merge($pool42, $pool43);

        $resume = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $active42 = new FakeQueryBuilder(FakeResult::fromFetchAll([]));
        $active43 = new FakeQueryBuilder(FakeResult::fromFetchAll([]));
        $limit24h = new FakeQueryBuilder(FakeResult::fromFetchOne(0));
        $attemptNo = new FakeQueryBuilder(FakeResult::fromFetchOne(2));
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 501);
        $db = new FakeDbConnection([$resume, $active42, $active43, $limit24h, $attemptNo, $insert]);

        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, $all);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')
            ->willReturnCallback(fn(array $ids): array => array_combine($ids, array_map(fn(int $questionId): array => [$this->makeAnswer($questionId * 10, $questionId, 'Answer')], $ids)));

        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            answerMapper: $answerMapper,
            courseService: $this->practiceCourseService($this->practiceCourse(questions: 4, minutes: 0, pass: 70), [10, 11, 20, 21], [42, 43]),
        );

        $payload = $service->startPracticeExam(7, 'alice');

        $this->assertSame('practice', $insert->insertValues['exam_kind']['value']);
        $this->assertSame('exam', $insert->insertValues['mode']['value']);
        $this->assertSame(70, $insert->insertValues['pass_percent']['value']);
        $this->assertNull($insert->insertValues['time_limit_seconds']['value'], '0 minutes = untimed');
        $this->assertSame(42, $insert->insertValues['pool_id']['value'], 'anchor = smallest involved pool');
        $this->assertSame(3, $insert->insertValues['attempt_no']['value']);
        $this->assertSame(4, $insert->insertValues['total_questions']['value']);
        $this->assertEqualsCanonicalizing([10, 11, 20, 21], array_column($payload['questions'], 'id'));
        $this->assertSame('practice', $payload['exam_kind']);
        $this->assertNull($payload['exam_deadline_at']);
    }

    /** The configured count is exact — also when PBQs are in the pool (the exam blueprint forces them all in). */
    public function testPracticeExamTakesExactlyTheConfiguredCount(): void {
        $all = [];
        for ($i = 1; $i <= 10; $i++) {
            $q = $this->makeQuestion($i, 42, 'Q' . $i);
            if ($i <= 4) {
                $q->setQuestionType('pbq');
            }
            $all[] = $q;
        }
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 502);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            $insert,
        ]);
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, $all);
        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            courseService: $this->practiceCourseService($this->practiceCourse(questions: 3, minutes: 45), range(1, 10), [42]),
        );

        $payload = $service->startPracticeExam(7, 'alice');

        $this->assertSame(3, $insert->insertValues['total_questions']['value']);
        $this->assertCount(3, json_decode($insert->insertValues['question_order_json']['value'], true));
        $this->assertSame(45 * 60, $insert->insertValues['time_limit_seconds']['value']);
        $this->assertCount(3, $payload['questions']);
    }

    /**
     * Codeberg #9 follow-up: limited to required pools with none marked is the instructor's to
     * fix, so it must not read as the generic "no questions" — and must not create a session.
     */
    public function testPracticeExamLimitedToRequiredPoolsRefusesWhenNoneIsMarked(): void {
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 503);
        $service = $this->createService(
            db: new FakeDbConnection([$insert]),
            courseService: $this->practiceCourseService($this->practiceCourse(), [], [], requiredOnly: true),
        );
        try {
            $service->startPracticeExam(7, 'alice');
            $this->fail('must refuse');
        } catch (\Exception $e) {
            $this->assertSame(TrainingService::PRACTICE_NO_REQUIRED_POOLS, $e->getMessage());
        }
        $this->assertSame([], $insert->insertValues);
    }

    public function testPracticeExamRefusedWhenDisabled(): void {
        $service = $this->createService(
            db: new FakeDbConnection([]),
            courseService: $this->practiceCourseService($this->practiceCourse(enabled: false), [10], [42]),
        );
        $this->expectExceptionMessage('Practice exams are not enabled for this course');
        $service->startPracticeExam(7, 'alice');
    }

    /**
     * A practice review reveals answers; while a certificate-relevant exam runs on one of the
     * course's pools, starting a practice exam would turn it into an answer oracle.
     */
    public function testPracticeExamRefusedWhileStandardExamRunsOnACoursePool(): void {
        $running = ['id' => 9, 'mode' => 'exam', 'pool_id' => 43, 'user_id' => 'alice', 'started_at' => time() - 60,
            'time_limit_seconds' => 3600, 'completed_at' => null];
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 503);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),            // active exam on pool 42
            new FakeQueryBuilder(FakeResult::fromFetchAll([$running])),    // active exam on pool 43
            $insert,
        ]);
        $service = $this->createService(
            db: $db,
            courseService: $this->practiceCourseService($this->practiceCourse(), [10, 20], [42, 43]),
        );
        try {
            $service->startPracticeExam(7, 'alice');
            $this->fail('must refuse');
        } catch (\Exception $e) {
            $this->assertStringContainsString('exam is active', $e->getMessage());
        }
        $this->assertSame([], $insert->insertValues);
    }

    /**
     * 2026-11 audit H4: a timed practice exam inside the grace period after its deadline is
     * neither resumed (questions handed out again) nor closed under the in-flight final batch.
     */
    public function testPracticeStartInsideGracePeriodNeitherResumesNorCloses(): void {
        $expired = ['id' => 601, 'pool_id' => 42, 'course_id' => 7, 'user_id' => 'alice', 'mode' => 'exam',
            'exam_kind' => 'practice', 'pass_percent' => 75, 'started_at' => time() - 605,
            'completed_at' => null, 'time_limit_seconds' => 600, 'total_questions' => 2,
            'correct_answers' => 0, 'attempt_no' => 1, 'question_order_json' => json_encode([10, 20])];
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),   // active exam on pool 42
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),   // active exam on pool 43
            new FakeQueryBuilder(FakeResult::fromFetch($expired)), // resume lookup
        ]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->practiceQuestionMapper(),
            courseService: $this->practiceCourseService($this->practiceCourse(true, 2, 10), [10, 20], [42, 43]),
        );

        try {
            $service->startPracticeExam(7, 'alice');
            $this->fail('a practice start inside the grace period must be refused');
        } catch (\Exception $e) {
            $this->assertSame('Exam timed out', $e->getMessage());
        }
        foreach ($db->issuedBuilders as $builder) {
            $this->assertFalse(
                $builder->table === 'learning_sessions' && in_array($builder->operation, ['insert', 'update'], true),
                'no new session and no close inside the grace period'
            );
        }
    }

    /**
     * GitHub #35 review: the oracle guard runs BEFORE the resume. Before, an open practice exam was
     * handed back although a counting exam was running on one of the course's pools.
     */
    public function testPracticeExamIsNotResumedWhileACountingExamRunsOnACoursePool(): void {
        $running = ['id' => 9, 'mode' => 'exam', 'pool_id' => 42, 'user_id' => 'alice', 'started_at' => time() - 60,
            'time_limit_seconds' => 3600, 'completed_at' => null, 'exam_kind' => null];
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([$running])), // active exam on pool 42
        ]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->practiceQuestionMapper(),
            courseService: $this->practiceCourseService($this->practiceCourse(), [10, 20], [42, 43]),
        );
        try {
            $service->startPracticeExam(7, 'alice');
            $this->fail('must refuse');
        } catch (\Exception $e) {
            $this->assertStringContainsString('exam is active', $e->getMessage());
        }
        $this->assertCount(1, $db->issuedBuilders, 'refused before the resume lookup');
    }

    /**
     * An open practice exam can hold questions of a pool that has since left the course. The guard
     * also looks at those pools: a counting exam running there blocks the resume.
     */
    public function testPracticeExamResumeChecksThePoolsOfTheOpenAttempt(): void {
        $open = ['id' => 610, 'pool_id' => 42, 'course_id' => 7, 'user_id' => 'alice', 'mode' => 'exam',
            'exam_kind' => 'practice', 'pass_percent' => 75, 'started_at' => time() - 30,
            'completed_at' => null, 'time_limit_seconds' => null, 'total_questions' => 2,
            'correct_answers' => 0, 'attempt_no' => 1, 'question_order_json' => json_encode([10, 50])];
        $running = ['id' => 9, 'mode' => 'exam', 'pool_id' => 44, 'user_id' => 'alice', 'started_at' => time() - 60,
            'time_limit_seconds' => 3600, 'completed_at' => null, 'exam_kind' => null];
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),          // active exam on pool 42 (course)
            new FakeQueryBuilder(FakeResult::fromFetch($open)),          // resume lookup
            new FakeQueryBuilder(FakeResult::fromFetchAll([$running])),  // active exam on pool 44 (left the course)
        ]);
        $questionMapper = $this->createMock(QuestionMapper::class);
        $questionMapper->method('findByIds')->willReturn([$this->makeQuestion(10, 42, 'A'), $this->makeQuestion(50, 44, 'C')]);
        $service = $this->createService(
            db: $db,
            questionMapper: $questionMapper,
            courseService: $this->practiceCourseService($this->practiceCourse(), [10], [42]),
        );
        try {
            $service->startPracticeExam(7, 'alice');
            $this->fail('must refuse');
        } catch (\Exception $e) {
            $this->assertStringContainsString('exam is active', $e->getMessage());
        }
    }

    /**
     * GitHub #35 review: the course practice exam resumes only its own kind. A pool practice run
     * (exam_kind 'pool_practice') holds one pool's questions — with practice_required_only maybe a
     * pool the course draw leaves out — and must never be handed back under the course card.
     */
    public function testPracticeExamResumeLooksOnlyAtCoursePracticeExams(): void {
        $resume = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 611);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([])), // active exam on pool 42
            $resume,
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),  // attempts last 24 h
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),  // attempt number
            $insert,
        ]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->poolQuestionMapper([$this->makeQuestion(10, 42, 'A')]),
            courseService: $this->practiceCourseService($this->practiceCourse(), [10], [42]),
        );

        $service->startPracticeExam(7, 'alice');

        $this->assertContains(['type' => 'eq', 'left' => 'exam_kind', 'right' => ['value' => 'practice', 'type' => null]], $resume->andWhereCalls);
        $this->assertSame('practice', $insert->insertValues['exam_kind']['value']);
    }

    /**
     * GitHub #35 (B4): the course practice exam never counts either; a gated course with content
     * not done does not lock it.
     */
    public function testCoursePracticeExamOnAGatedCourseIsNotLocked(): void {
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 612);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([])), // active exam on pool 42
            new FakeQueryBuilder(FakeResult::fromFetch(false)), // resume
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),  // attempts last 24 h
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),  // attempt number
            $insert,
        ]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->poolQuestionMapper([$this->makeQuestion(10, 42, 'A')]),
            courseService: $this->practiceCourseService($this->practiceCourse(), [10], [42], gatedCourseIds: [7]),
            videoProgressService: $this->refusingGateNeverAsked(),
        );

        $service->startPracticeExam(7, 'alice');

        $this->assertSame('practice', $insert->insertValues['exam_kind']['value']);
    }

    // ── GitHub #35: pool practice run ("Practice run" card in a pool's exam mode) ───────────────

    /** @param int[] $questionIds */
    private function poolPracticeCourseService(\OCA\Learning\Db\Course $course, array $questionIds, array $gatedCourseIds = []): CourseService {
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('getGatedCourseIdsForPool')->willReturn($gatedCourseIds);
        $courseService->expects($this->never())->method('resolveCoursePracticeContext');
        $courseService->method('resolveCoursePoolContext')->willReturnCallback(
            function (int $courseId, int $poolId, string $userId) use ($course, $questionIds): array {
                $this->assertSame([7, 42, 'alice'], [$courseId, $poolId, $userId], 'the course context of exactly this pool');
                return ['course' => $course, 'course_pool' => null, 'is_instructor' => false, 'question_ids' => $questionIds];
            }
        );
        return $courseService;
    }

    /** @param Question[] $questions */
    private function poolQuestionMapper(array $questions): QuestionMapper {
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, $questions);
        return $questionMapper;
    }

    /**
     * The practice run never counts: it is stored as exam_kind='practice' (every certificate,
     * attempt and cooldown query filters exam_kind IS NULL) with the course's practice pass mark
     * frozen at start. Its length is the course's practice count — not raised to the 45-question
     * minimum of a counting course exam — and it draws from this pool's course context only.
     */
    public function testPoolPracticeRunIsStoredAsPracticeWithTheCoursePracticeRules(): void {
        $questions = [];
        for ($i = 1; $i <= 60; $i++) {
            $questions[] = $this->makeQuestion($i, 42, 'Q' . $i);
        }
        $activeExam = new FakeQueryBuilder(FakeResult::fromFetchAll([]));
        $resume = new FakeQueryBuilder(FakeResult::fromFetch(false));
        $limit24h = new FakeQueryBuilder(FakeResult::fromFetchOne(0));
        $attemptNo = new FakeQueryBuilder(FakeResult::fromFetchOne(0));
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 701);
        $db = new FakeDbConnection([$activeExam, $resume, $limit24h, $attemptNo, $insert]);

        $service = $this->createService(
            db: $db,
            questionMapper: $this->poolQuestionMapper($questions),
            courseService: $this->poolPracticeCourseService($this->practiceCourse(questions: 20, minutes: 15, pass: 65), range(1, 60)),
        );

        $payload = $service->startPoolPracticeExam(42, 7, 'alice');

        $this->assertSame('pool_practice', $insert->insertValues['exam_kind']['value'], 'its own kind, so the course practice exam never resumes it');
        $this->assertSame('exam', $insert->insertValues['mode']['value']);
        $this->assertSame(65, $insert->insertValues['pass_percent']['value'], 'course practice pass mark, frozen');
        $this->assertSame(7, $insert->insertValues['course_id']['value']);
        $this->assertSame(42, $insert->insertValues['pool_id']['value']);
        $this->assertSame(20, $insert->insertValues['total_questions']['value'], 'practice count, not the counting minimum of 45');
        $this->assertSame(15 * 60, $insert->insertValues['time_limit_seconds']['value']);
        $this->assertSame(1, $insert->insertValues['attempt_no']['value']);
        $this->assertSame('practice', $payload['exam_kind']);
        $this->assertCount(20, $payload['questions']);
    }

    /** A pool smaller than the configured practice count is used in full. */
    public function testPoolPracticeRunUsesASmallPoolInFull(): void {
        $questions = [$this->makeQuestion(1, 42, 'A'), $this->makeQuestion(2, 42, 'B'), $this->makeQuestion(3, 42, 'C')];
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 702);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            $insert,
        ]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->poolQuestionMapper($questions),
            courseService: $this->poolPracticeCourseService($this->practiceCourse(questions: 20), [1, 2, 3]),
        );

        $service->startPoolPracticeExam(42, 7, 'alice');

        $this->assertSame(3, $insert->insertValues['total_questions']['value']);
        $this->assertNull($insert->insertValues['time_limit_seconds']['value'], '0 minutes = untimed');
    }

    /**
     * GitHub #35 (B4): a practice run never counts, so the required-content gate does not lock it:
     * the pool belongs to gated course 7 whose content is not done, and the run still starts.
     */
    public function testPoolPracticeRunOnAGatedCourseIsNotLocked(): void {
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 704);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            $insert,
        ]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->poolQuestionMapper([$this->makeQuestion(1, 42, 'A'), $this->makeQuestion(2, 42, 'B')]),
            courseService: $this->poolPracticeCourseService($this->practiceCourse(questions: 20), [1, 2], gatedCourseIds: [7]),
            videoProgressService: $this->refusingGateNeverAsked(),
        );

        $service->startPoolPracticeExam(42, 7, 'alice');

        $this->assertSame('pool_practice', $insert->insertValues['exam_kind']['value']);
        $this->assertSame(2, $insert->insertValues['total_questions']['value']);
    }

    public function testPoolPracticeRunRefusedWhenTheCourseOffersNoPracticeExams(): void {
        $insert = new FakeQueryBuilder(new FakeResult(), 0, 703);
        $service = $this->createService(
            db: new FakeDbConnection([$insert]),
            questionMapper: $this->poolQuestionMapper([$this->makeQuestion(1, 42, 'A')]),
            courseService: $this->poolPracticeCourseService($this->practiceCourse(enabled: false), [1]),
        );
        try {
            $service->startPoolPracticeExam(42, 7, 'alice');
            $this->fail('must refuse');
        } catch (\Exception $e) {
            $this->assertSame('Practice exams are not enabled for this course', $e->getMessage());
        }
        $this->assertSame([], $insert->insertValues);
    }

    /**
     * While a counting exam runs on the pool, a practice run (whose review reveals answers) is
     * refused before anything else — no resume, no new session.
     */
    public function testPoolPracticeRunRefusedWhileACountingExamRunsOnThePool(): void {
        $running = ['id' => 9, 'mode' => 'exam', 'pool_id' => 42, 'user_id' => 'alice', 'started_at' => time() - 60,
            'time_limit_seconds' => 3600, 'completed_at' => null];
        $activeExam = new FakeQueryBuilder(FakeResult::fromFetchAll([$running]));
        $db = new FakeDbConnection([$activeExam]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->poolQuestionMapper([$this->makeQuestion(1, 42, 'A')]),
            courseService: $this->poolPracticeCourseService($this->practiceCourse(), [1]),
        );
        try {
            $service->startPoolPracticeExam(42, 7, 'alice');
            $this->fail('must refuse');
        } catch (\Exception $e) {
            $this->assertStringContainsString('exam is active', $e->getMessage());
        }
        $this->assertCount(1, $db->issuedBuilders, 'no resume lookup and no insert after the refusal');
        $this->assertSame(['type' => 'isNull', 'field' => 'exam_kind'], $activeExam->andWhereCalls[2] ?? null, 'the guard looks at counting exams');
    }

    /** An open practice attempt is resumed only from this course AND this pool. */
    public function testPoolPracticeRunResumeIsScopedToCourseAndPool(): void {
        $open = ['id' => 704, 'pool_id' => 42, 'course_id' => 7, 'user_id' => 'alice', 'mode' => 'exam',
            'exam_kind' => 'practice', 'pass_percent' => 75, 'started_at' => time() - 30,
            'completed_at' => null, 'time_limit_seconds' => null, 'total_questions' => 1,
            'correct_answers' => 0, 'attempt_no' => 1, 'question_order_json' => json_encode([1])];
        $resume = new FakeQueryBuilder(FakeResult::fromFetch($open));
        $db = new FakeDbConnection([new FakeQueryBuilder(FakeResult::fromFetchAll([])), $resume]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->poolQuestionMapper([$this->makeQuestion(1, 42, 'A')]),
            courseService: $this->poolPracticeCourseService($this->practiceCourse(), [1]),
        );

        $payload = $service->startPoolPracticeExam(42, 7, 'alice');

        $this->assertTrue($payload['resumed']);
        $this->assertSame(704, $payload['session_id']);
        $conditions = array_merge($resume->whereCalls, $resume->andWhereCalls);
        $fields = array_map(static fn(array $c): string => (string)($c['left'] ?? $c['field'] ?? ''), $conditions);
        $this->assertContains('course_id', $fields);
        $this->assertContains('pool_id', $fields);
        // Never a course practice exam: its anchor pool_id may be this pool while its questions
        // span the whole course.
        $this->assertContains(['type' => 'eq', 'left' => 'exam_kind', 'right' => ['value' => 'pool_practice', 'type' => null]], $resume->andWhereCalls);
        $this->assertSame('practice', $payload['exam_kind'], 'clients see one practice kind');
        foreach ($db->issuedBuilders as $builder) {
            $this->assertNotSame('insert', $builder->operation, 'a resume never inserts');
        }
    }

    private function completedPracticeSession(int $correct, int $total, int $pass): array {
        return ['id' => 600, 'pool_id' => 42, 'course_id' => 7, 'user_id' => 'alice', 'mode' => 'exam',
            'exam_kind' => 'practice', 'pass_percent' => $pass, 'started_at' => time() - 600,
            'completed_at' => time() - 10, 'time_limit_seconds' => null, 'total_questions' => $total,
            'correct_answers' => $correct, 'attempt_no' => 1, 'question_order_json' => json_encode([10, 20])];
    }

    private function practiceQuestionMapper(): QuestionMapper {
        $questionMapper = $this->createMock(QuestionMapper::class);
        $questionMapper->method('findByIds')->willReturn([$this->makeQuestion(10, 42, 'A'), $this->makeQuestion(20, 43, 'B')]);
        return $questionMapper;
    }

    /**
     * Pass verdict is integer math against the threshold stored at start: 74.6 % rounds to 75
     * but must not pass 75 %. The review carries the explanation (practice only).
     */
    public function testPracticeCompletionVerdictAndExplanations(): void {
        $session = $this->completedPracticeSession(97, 130, 75); // 74.6 %
        $uaRow = ['id' => 1, 'question_id' => 10, 'is_correct' => '1', 'answer_id' => 100, 'answer_ids' => null,
            'question_text' => 'A', 'question_type' => 'single', 'question_explanation' => 'Because of ICAO Annex 10.'];
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),          // verifySessionOwnership
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),             // active exam on pool 42
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),             // active exam on pool 43
            new FakeQueryBuilder(FakeResult::fromFetchAll([$uaRow])),       // review: user answers
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 100, 'question_id' => 10, 'text' => 'Yes', 'is_correct' => '1']])), // all answers, one query
        ]);
        $service = $this->createService(db: $db, questionMapper: $this->practiceQuestionMapper());

        $result = $service->completeSession(600, 'alice');

        $this->assertSame('practice', $result['exam_kind']);
        $this->assertSame(75, $result['pass_percent']);
        $this->assertFalse($result['passed'], '74.6 % must not pass 75 %');
        $this->assertFalse($result['review_withheld']);
        $this->assertSame('Because of ICAO Annex 10.', $result['review'][0]['explanation']);
    }

    /** A completed pool practice run gets the practice verdict and reads as 'practice' to the client. */
    public function testPoolPracticeRunCompletionIsAPracticeVerdict(): void {
        $session = ['exam_kind' => 'pool_practice'] + $this->completedPracticeSession(3, 4, 75);
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
        ]);
        $service = $this->createService(db: $db, questionMapper: $this->practiceQuestionMapper());

        $result = $service->completeSession(600, 'alice');

        $this->assertSame('practice', $result['exam_kind']);
        $this->assertSame(75, $result['pass_percent']);
        $this->assertTrue($result['passed']);
        $this->assertFalse($result['review_withheld']);
    }

    /**
     * GitHub #35: the badge check must learn that a session is a practice attempt, or it hands out
     * exam badges (quick_thinker) for it. A key no reader gets would fail silently.
     */
    public function testCompletingAPracticeAttemptTellsTheBadgeCheckItsExamKind(): void {
        $open = ['completed_at' => null] + ['exam_kind' => 'pool_practice'] + $this->completedPracticeSession(4, 4, 75);
        $done = ['completed_at' => time()] + $open;
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($open)),   // verifySessionOwnership
            new FakeQueryBuilder(new FakeResult(), 1),             // mark completed
            new FakeQueryBuilder(FakeResult::fromFetch($done)),   // re-read the session
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),   // active exam on pool 42
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),   // active exam on pool 43
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),   // review: user answers
        ]);
        $calls = [];
        $badgeService = $this->createMock(BadgeService::class);
        $badgeService->method('checkAndAward')->willReturnCallback(
            static function (string $userId, string $context, array $data) use (&$calls): array {
                $calls[$context] = $data;
                return [];
            }
        );
        $xpService = $this->createMock(XpService::class);
        $xpService->method('calculateXp')->willReturn(['level' => 1]);
        $streakService = $this->createMock(StreakService::class);
        $streakService->method('getStreak')->willReturn(['current_streak' => 0]);
        $service = $this->createService(
            db: $db,
            questionMapper: $this->practiceQuestionMapper(),
            badgeService: $badgeService,
            streakService: $streakService,
            xpService: $xpService,
        );

        $service->completeSession(600, 'alice');

        $this->assertArrayHasKey('session_complete', $calls, 'the badge check ran');
        $this->assertSame('exam', $calls['session_complete']['mode']);
        $this->assertSame('pool_practice', $calls['session_complete']['exam_kind']);
    }

    public function testPracticeCompletionPassesAtThreshold(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->completedPracticeSession(3, 4, 75))),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
        ]);
        $service = $this->createService(db: $db, questionMapper: $this->practiceQuestionMapper());

        $this->assertTrue($service->completeSession(600, 'alice')['passed']);
    }

    /**
     * complete() on an OLD practice session while a certificate-relevant exam runs on one of its
     * pools must not hand out the review — that path is the one an attacker would use.
     */
    public function testPracticeReviewWithheldWhileStandardExamRuns(): void {
        $running = ['id' => 9, 'mode' => 'exam', 'pool_id' => 43, 'user_id' => 'alice', 'started_at' => time() - 60,
            'time_limit_seconds' => 3600, 'completed_at' => null];
        $reviewQuery = new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 1]]));
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->completedPracticeSession(1, 2, 50))),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([$running])),
            // the score check walks the attempt's pools again: 42 free, 43 with the running exam
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([$running])),
            $reviewQuery,
        ]);
        $service = $this->createService(db: $db, questionMapper: $this->practiceQuestionMapper());

        $result = $service->completeSession(600, 'alice');

        $this->assertTrue($result['review_withheld']);
        $this->assertSame([], $result['review']);
        $this->assertSame([], $reviewQuery->selects, 'the review query must never run');
        // The score and the verdict hold the answers taken on pool 43 during its exam.
        $this->assertNull($result['correct_answers']);
        $this->assertNull($result['score_percentage']);
        $this->assertNull($result['passed']);
    }

    /**
     * Audit #85: a refused exam start (here: the attempt limit) must not close a training session
     * that is open on the pool in another tab — its next answer would fail with "Session already
     * completed" although no exam ever started.
     */
    public function testRefusedExamStartLeavesOpenTrainingSessionsAlone(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),   // active exam lookup
            new FakeQueryBuilder(FakeResult::fromFetchOne(1)),    // attempts in the last 24 h: limit (1 with the mocked IConfig) reached
        ]);
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [$this->makeQuestion(10, 42, 'Q')]);
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $service = $this->createService(db: $db, questionMapper: $questionMapper, poolMapper: $poolMapper);

        try {
            $service->startSession(42, 'alice', null, 'exam');
            $this->fail('the attempt limit must refuse the start');
        } catch (\Exception $e) {
            $this->assertSame('Exam attempt limit reached for the last 24 hours', $e->getMessage());
        }

        foreach ($db->issuedBuilders as $builder) {
            $this->assertNotSame('update', $builder->operation, 'no session may be closed by a refused start');
        }
    }

    public function testRefusedExamStartForAnEmptyPoolLeavesOpenTrainingSessionsAlone(): void {
        $db = new FakeDbConnection([new FakeQueryBuilder(FakeResult::fromFetch(false))]);
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, []);
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $service = $this->createService(db: $db, questionMapper: $questionMapper, poolMapper: $poolMapper);

        try {
            $service->startSession(42, 'alice', null, 'exam');
            $this->fail('an empty pool must refuse the start');
        } catch (\Exception $e) {
            $this->assertSame('No questions in this pool', $e->getMessage());
        }

        foreach ($db->issuedBuilders as $builder) {
            $this->assertNotSame('update', $builder->operation, 'no session may be closed by a refused start');
        }
    }

    /**
     * Audit #31: aborting a counting exam used to delete it, so the attempt limit and the
     * cooldown never saw it. It is completed as a counted attempt and audited instead.
     */
    public function testAbortingACountingExamCompletesItInsteadOfDeletingIt(): void {
        $session = ['id' => 77, 'pool_id' => 42, 'user_id' => 'alice', 'mode' => 'exam', 'exam_kind' => null,
            'started_at' => time() - 60, 'time_limit_seconds' => 3600, 'completed_at' => null, 'attempt_no' => 2];
        $completeBuilder = new FakeQueryBuilder(new FakeResult(), 1);
        $auditBuilder = new FakeQueryBuilder();
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),   // ownership
            $completeBuilder,
            $auditBuilder,
        ]);
        $service = $this->createService(db: $db);

        $service->abortSession(77, 'alice');

        foreach ($db->issuedBuilders as $builder) {
            $this->assertNotSame('delete', $builder->operation, 'a counting exam must never be deleted');
        }
        $this->assertSame('update', $completeBuilder->operation);
        $this->assertSame('learning_sessions', $completeBuilder->table);
        $this->assertArrayHasKey('completed_at', $completeBuilder->setCalls);
        $this->assertSame('insert', $auditBuilder->operation);
        $this->assertSame('learning_audit_events', $auditBuilder->table);
        $this->assertSame('exam_aborted', $auditBuilder->insertValues['event_key']['value']);
    }

    /** An exam past its grace period is recorded as a timeout, not as an abort, and not deleted. */
    public function testAbortingAnExpiredCountingExamClosesItAsTimeout(): void {
        $session = ['id' => 77, 'pool_id' => 42, 'user_id' => 'alice', 'mode' => 'exam', 'exam_kind' => null,
            'started_at' => time() - 4000, 'time_limit_seconds' => 600, 'completed_at' => null, 'attempt_no' => 1];
        $closeBuilder = new FakeQueryBuilder(new FakeResult(), 1);
        $auditBuilder = new FakeQueryBuilder();
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            $closeBuilder,
            $auditBuilder,
        ]);
        $service = $this->createService(db: $db);

        $service->abortSession(77, 'alice');

        $this->assertCount(3, $db->issuedBuilders, 'no further write after the timeout close');
        $this->assertSame('update', $closeBuilder->operation);
        $this->assertSame('exam_timeout_auto_complete', $auditBuilder->insertValues['event_key']['value']);
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function deletableSessionProvider(): iterable {
        yield 'training' => ['training', null];
        yield 'course practice exam' => ['exam', TrainingService::EXAM_KIND_PRACTICE];
        yield 'pool practice run' => ['exam', TrainingService::EXAM_KIND_POOL_PRACTICE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deletableSessionProvider')]
    public function testAbortStillDeletesSessionsThatNeverCount(string $mode, ?string $examKind): void {
        $session = ['id' => 5, 'pool_id' => 42, 'user_id' => 'alice', 'mode' => $mode, 'exam_kind' => $examKind,
            'started_at' => time() - 60, 'time_limit_seconds' => null, 'completed_at' => null];
        $answersDelete = new FakeQueryBuilder();
        $sessionDelete = new FakeQueryBuilder();
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            $answersDelete,
            $sessionDelete,
        ]);
        $service = $this->createService(db: $db);

        $service->abortSession(5, 'alice');

        $this->assertSame(['delete', 'learning_user_answers'], [$answersDelete->operation, $answersDelete->table]);
        $this->assertSame(['delete', 'learning_sessions'], [$sessionDelete->operation, $sessionDelete->table]);
    }

    /**
     * Audit #168: a failing audit insert used to vanish without a trace. It is logged as an
     * error — event and session only, never the context.
     */
    public function testFailingAuditInsertIsLogged(): void {
        $session = ['id' => 77, 'pool_id' => 42, 'user_id' => 'alice', 'mode' => 'exam', 'exam_kind' => null,
            'started_at' => time() - 60, 'time_limit_seconds' => 3600, 'completed_at' => null, 'attempt_no' => 2];
        $failingAudit = new class extends FakeQueryBuilder {
            public function executeStatement(): int {
                throw new \RuntimeException('audit table unavailable, params: secret-context');
            }
        };
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            new FakeQueryBuilder(new FakeResult(), 1),
            $failingAudit,
        ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(function (array $context): bool {
                $this->assertSame('exam_aborted', $context['event_key']);
                $this->assertSame(77, $context['session_id']);
                $this->assertStringNotContainsString('secret-context', (string)json_encode($context));
                return true;
            })
        );
        $service = $this->createService(db: $db, logger: $logger);

        $service->abortSession(77, 'alice');
    }

    /**
     * Audit #210: loading a session's questions read the answers per question (N+1). They come
     * from one grouped findByQuestions() call now.
     */
    public function testSessionQuestionsLoadAllAnswersInOneQuery(): void {
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),   // active exam on pool
            new FakeQueryBuilder(new FakeResult(), 0, 99),        // insert
        ]);
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [
            $this->makeQuestion(10, 42, 'First'),
            $this->makeQuestion(11, 42, 'Second'),
            $this->makeQuestion(12, 42, 'Third'),
        ]);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->expects($this->never())->method('findByQuestion');
        $answerMapper->expects($this->once())->method('findByQuestions')
            ->willReturnCallback(function (array $ids): array {
                sort($ids);
                $this->assertSame([10, 11, 12], $ids);
                return [10 => [$this->makeAnswer(100, 10, 'A10')], 12 => [$this->makeAnswer(120, 12, 'A12')]];
            });
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $service = $this->createService(db: $db, questionMapper: $questionMapper, answerMapper: $answerMapper, poolMapper: $poolMapper);

        $payload = $service->startSession(42, 'alice', null, 'training');

        $byId = array_column($payload['questions'], null, 'id');
        $this->assertSame([100], array_column($byId[10]['answers'], 'id'));
        $this->assertSame([], $byId[11]['answers'], 'a question without answers keeps an empty list');
        $this->assertSame([120], array_column($byId[12]['answers'], 'id'));
        $this->assertArrayNotHasKey('is_correct', $byId[10]['answers'][0]);
    }

    /**
     * Audit #210 + #239: the exam review reads every answer of the answered questions in one query
     * (it was two per question), derives the correct ones from is_correct, and carries an
     * instructor note only when it is marked visible.
     */
    public function testExamReviewLoadsAnswersOnceAndCarriesOnlyVisibleNotes(): void {
        $session = [
            'id' => 700, 'pool_id' => 42, 'user_id' => 'alice', 'mode' => 'exam', 'exam_kind' => null,
            'started_at' => time() - 600, 'completed_at' => time() - 10, 'time_limit_seconds' => 0,
            'total_questions' => 2, 'correct_answers' => 1, 'attempt_no' => 1,
        ];
        $uaRows = [
            ['id' => 1, 'question_id' => 10, 'is_correct' => '1', 'answer_id' => 100, 'answer_ids' => null,
                'question_text' => 'Q10', 'question_type' => 'single', 'question_explanation' => '',
                'question_instructor_note' => 'Remember the port list.', 'question_note_visible' => '1'],
            ['id' => 2, 'question_id' => 11, 'is_correct' => '0', 'answer_id' => 111, 'answer_ids' => null,
                'question_text' => 'Q11', 'question_type' => 'single', 'question_explanation' => '',
                'question_instructor_note' => 'Instructor eyes only.', 'question_note_visible' => '0'],
        ];
        $answersQuery = new FakeQueryBuilder(FakeResult::fromFetchAll([
            ['id' => 100, 'question_id' => 10, 'text' => 'Yes', 'is_correct' => '1'],
            ['id' => 101, 'question_id' => 10, 'text' => 'No', 'is_correct' => '0'],
            ['id' => 110, 'question_id' => 11, 'text' => 'Right', 'is_correct' => '1'],
            ['id' => 111, 'question_id' => 11, 'text' => 'Wrong', 'is_correct' => '0'],
        ]));
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),   // verifySessionOwnership
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),      // review level: the pool is in no course
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),           // no other exam running on the pool
            new FakeQueryBuilder(FakeResult::fromFetchAll($uaRows)), // review: user answers
            $answersQuery,                                           // review: all answers, once
        ]);
        $service = $this->createService(db: $db);

        $result = $service->completeSession(700, 'alice');

        $this->assertCount(5, $db->issuedBuilders, 'no query per answered question');
        $review = array_column($result['review'], null, 'questionId');
        $this->assertSame([100], $review[10]['correct_answer_ids']);
        $this->assertSame(['Yes'], $review[10]['correct_answer_texts']);
        $this->assertSame([110], $review[11]['correct_answer_ids']);
        $this->assertSame([111], $review[11]['user_answer_ids']);
        $this->assertSame([false, true], array_column($review[11]['answers'], 'was_selected'));
        $this->assertSame('Remember the port list.', $review[10]['instructor_note']);
        $this->assertNull($review[11]['instructor_note'], 'a hidden note never reaches the learner');
    }

    private const RICH = [
        'option_feedback' => [['answer_id' => 100, 'position' => 0, 'is_correct' => true, 'why' => 'Right.', 'misconception' => null]],
        'background_fact' => 'Background.',
        'key_takeaway' => 'Takeaway.',
    ];

    /**
     * GitHub #66: the hint is the one rich feedback field that comes with the question — in
     * training, never in an exam attempt.
     */
    public function testTheTrainingPayloadCarriesTheHintAndTheExamPayloadDoesNot(): void {
        $question = $this->makeQuestion(10, 42, 'Q');
        $question->setHint('Look at the port number.');
        $question->setOptionFeedback('[{"position":0,"why":"Right.","misconception":null}]');
        $question->setBackgroundFact('Background.');
        $build = function (FakeDbConnection $db) use ($question): TrainingService {
            $questionMapper = $this->createMock(QuestionMapper::class);
            $this->stubQuestions($questionMapper, [$question]);
            $answerMapper = $this->createMock(AnswerMapper::class);
            $answerMapper->method('findByQuestions')->willReturn([10 => [$this->makeAnswer(100, 10, 'A')]]);
            $poolMapper = $this->createMock(PoolMapper::class);
            $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
            return $this->createService(db: $db, questionMapper: $questionMapper, answerMapper: $answerMapper, poolMapper: $poolMapper);
        };

        $training = $build(new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(new FakeResult(), 0, 99),
        ]))->startSession(42, 'alice', null, 'training')['questions'][0];
        $this->assertSame('Look at the port number.', $training['hint']);
        foreach (['option_feedback', 'background_fact', 'key_takeaway', 'rich_feedback'] as $field) {
            $this->assertArrayNotHasKey($field, $training, 'the post-answer feedback never comes with the question');
        }

        $exam = $build(new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(new FakeResult(), 1),
            new FakeQueryBuilder(new FakeResult(), 0, 99),
        ]))->startSession(42, 'alice', null, 'exam')['questions'][0];
        $this->assertArrayNotHasKey('hint', $exam);
        $this->assertStringNotContainsString('port number', (string)json_encode($exam));
    }

    /** @return list<FakeQueryBuilder> the queries of a single-choice training answer, up to the reveal */
    private function singleAnswerQueries(bool $examRunsOnPool): array {
        $session = ['id' => 500, 'pool_id' => 42, 'user_id' => 'alice', 'mode' => 'training', 'exam_kind' => null,
            'started_at' => time() - 60, 'completed_at' => null, 'time_limit_seconds' => null,
            'total_questions' => 1, 'correct_answers' => 0, 'question_order_json' => json_encode([10])];
        return [
            new FakeQueryBuilder(FakeResult::fromFetch($session)),                                   // verifySessionOwnership
            new FakeQueryBuilder(FakeResult::fromFetchAll($examRunsOnPool                            // active exam on pool
                ? [['id' => 7, 'pool_id' => 42, 'mode' => 'exam', 'started_at' => time() - 60, 'completed_at' => null, 'time_limit_seconds' => null]]
                : [])),
            new FakeQueryBuilder(FakeResult::fromFetch(['id' => 10])),                               // question belongs to the pool
            new FakeQueryBuilder(FakeResult::fromFetch(false)),                                      // not answered yet
            new FakeQueryBuilder(FakeResult::fromFetch(['question_type' => 'single'])),              // type
            new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => '1'])),                      // chosen answer
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 100, 'text' => 'A']])),          // correct answers
            new FakeQueryBuilder(new FakeResult(), 1),                                               // insert
        ];
    }

    public function testTheAnswerResponseCarriesTheRichFeedback(): void {
        $rich = $this->createMock(RichFeedbackService::class);
        $rich->expects($this->once())->method('forQuestion')->with(10, null)->willReturn(self::RICH);
        $streak = $this->createMock(StreakService::class);
        $streak->method('getStreak')->willReturn(['current_streak' => 0]);
        $service = $this->createService(db: new FakeDbConnection($this->singleAnswerQueries(false)), streakService: $streak, richFeedbackService: $rich);

        $result = $service->submitAnswer(500, 10, 100, 'alice');

        $this->assertTrue($result['is_correct']);
        $this->assertSame(self::RICH, $result['rich_feedback']);
    }

    /** While a counting exam runs on the pool the answer response reveals nothing, feedback included. */
    public function testASuppressedAnswerResponseCarriesNoRichFeedback(): void {
        $rich = $this->createMock(RichFeedbackService::class);
        $rich->expects($this->never())->method('forQuestion');
        $service = $this->createService(db: new FakeDbConnection($this->singleAnswerQueries(true)), richFeedbackService: $rich);

        $result = $service->submitAnswer(500, 10, 100, 'alice');

        $this->assertSame(['recorded' => true, 'suppressed' => true], $result);
    }

    /** Today's review policy: the practice review explains, the counting review does not. */
    public function testOnlyThePracticeReviewCarriesTheRichFeedback(): void {
        $uaRow = ['id' => 1, 'question_id' => 10, 'is_correct' => '1', 'answer_id' => 100, 'answer_ids' => null,
            'question_text' => 'A', 'question_type' => 'single', 'question_explanation' => 'Because.'];
        $answers = [['id' => 100, 'question_id' => 10, 'text' => 'Yes', 'is_correct' => '1']];

        $rich = $this->createMock(RichFeedbackService::class);
        $rich->expects($this->once())->method('forQuestions')->with([10], null)->willReturn([10 => self::RICH]);
        $practice = $this->createService(db: new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($this->completedPracticeSession(1, 2, 50))),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([$uaRow])),
            new FakeQueryBuilder(FakeResult::fromFetchAll($answers)),
        ]), questionMapper: $this->practiceQuestionMapper(), richFeedbackService: $rich)->completeSession(600, 'alice');
        $this->assertSame(self::RICH, $practice['review'][0]['rich_feedback']);

        $none = $this->createMock(RichFeedbackService::class);
        $none->expects($this->never())->method('forQuestions');
        $counting = $this->createService(db: new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(['exam_kind' => null] + $this->completedPracticeSession(1, 2, 50))),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => null]])), // course review level: full
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),           // no other exam running on the pool
            new FakeQueryBuilder(FakeResult::fromFetchAll([$uaRow])),
            new FakeQueryBuilder(FakeResult::fromFetchAll($answers)),
        ]), richFeedbackService: $none)->completeSession(600, 'alice');
        $this->assertArrayNotHasKey('rich_feedback', $counting['review'][0]);
        $this->assertArrayNotHasKey('explanation', $counting['review'][0]);
    }

    // ── Review level of a graded exam (course setting exam_review) ───────────────────────────

    /** A completed graded exam of course 7: Q10 right, Q11 wrong, with a visible note on Q10. */
    private function gradedReviewFixture(): array {
        $session = [
            'id' => 710, 'pool_id' => 42, 'course_id' => 7, 'user_id' => 'alice', 'mode' => 'exam', 'exam_kind' => null,
            'started_at' => time() - 600, 'completed_at' => time() - 10, 'time_limit_seconds' => 0,
            'total_questions' => 2, 'correct_answers' => 1, 'attempt_no' => 1,
        ];
        $uaRows = [
            ['id' => 1, 'question_id' => 10, 'is_correct' => '1', 'answer_id' => 100, 'answer_ids' => null,
                'question_text' => 'Q10', 'question_type' => 'single', 'question_explanation' => 'Because ten.',
                'question_scenario' => null, 'question_instructor_note' => 'Remember the port list.', 'question_note_visible' => '1'],
            ['id' => 2, 'question_id' => 11, 'is_correct' => '0', 'answer_id' => 111, 'answer_ids' => null,
                'question_text' => 'Q11', 'question_type' => 'single', 'question_explanation' => '',
                'question_scenario' => null, 'question_instructor_note' => '', 'question_note_visible' => '0'],
        ];
        $answers = [
            ['id' => 100, 'question_id' => 10, 'text' => 'Yes', 'is_correct' => '1'],
            ['id' => 101, 'question_id' => 10, 'text' => 'No', 'is_correct' => '0'],
            ['id' => 110, 'question_id' => 11, 'text' => 'SecretRight', 'is_correct' => '1'],
            ['id' => 111, 'question_id' => 11, 'text' => 'Wrong', 'is_correct' => '0'],
        ];
        return [$session, $uaRows, $answers];
    }

    public function testGradedExamWithoutReviewSettingKeepsTheFullReview(): void {
        [$session, $uaRows, $answers] = $this->gradedReviewFixture();
        $result = $this->createService(db: new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => null]])),       // exam_review NULL = full
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),           // no other exam running on the pool
            new FakeQueryBuilder(FakeResult::fromFetchAll($uaRows)),
            new FakeQueryBuilder(FakeResult::fromFetchAll($answers)),
        ]))->completeSession(710, 'alice');

        $this->assertSame('full', $result['review_level']);
        $review = array_column($result['review'], null, 'questionId');
        $this->assertSame([110], $review[11]['correct_answer_ids']);
        $this->assertSame(['SecretRight'], $review[11]['correct_answer_texts']);
    }

    /**
     * Level 'wrong': the learner sees which questions were wrong and what they picked, but nothing
     * that names or marks the correct answer — no correct ids or texts, no per-option correctness,
     * no instructor note, no explanation.
     */
    public function testGradedExamReviewLevelWrongWithholdsTheCorrectAnswers(): void {
        [$session, $uaRows, $answers] = $this->gradedReviewFixture();
        $result = $this->createService(db: new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => 'wrong']])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),           // no other exam running on the pool
            new FakeQueryBuilder(FakeResult::fromFetchAll($uaRows)),
            new FakeQueryBuilder(FakeResult::fromFetchAll($answers)),
        ]))->completeSession(710, 'alice');

        $this->assertSame('wrong', $result['review_level']);
        $review = array_column($result['review'], null, 'questionId');
        $this->assertTrue($review[10]['is_correct']);
        $this->assertFalse($review[11]['is_correct']);
        $this->assertSame([111], $review[11]['user_answer_ids']);
        $this->assertTrue($review[11]['answers_withheld']);
        foreach ($review as $entry) {
            foreach (['correct_answer_ids', 'correct_answer_texts', 'instructor_note', 'explanation', 'rich_feedback'] as $field) {
                $this->assertArrayNotHasKey($field, $entry);
            }
            foreach ($entry['answers'] as $option) {
                $this->assertSame(['id', 'text', 'was_selected'], array_keys($option));
            }
        }
        $this->assertSame([false, true], array_column($review[11]['answers'], 'was_selected'));
        $json = (string)json_encode($result);
        $this->assertStringNotContainsString('is_correct":true,"was_selected', $json);
        $this->assertStringNotContainsString('Remember the port list', $json);
    }

    /** Level 'score': no review entries at all, and no query reads the answers. */
    public function testGradedExamReviewLevelScoreReturnsNoQuestions(): void {
        [$session] = $this->gradedReviewFixture();
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => 'score']])),
        ]);
        $result = $this->createService(db: $db)->completeSession(710, 'alice');

        $this->assertSame('score', $result['review_level']);
        $this->assertSame([], $result['review']);
        $this->assertTrue($result['review_withheld']);
        $this->assertSame(1, $result['correct_answers']);
        $this->assertSame(2, $result['total_questions']);
        $this->assertCount(2, $db->issuedBuilders, 'the answers are not even read');
    }

    /** The one answer row of an open question is its model answer: level 'wrong' sends no rows for it. */
    public function testReviewLevelWrongSendsNoModelAnswerOfAnOpenQuestion(): void {
        [$session] = $this->gradedReviewFixture();
        $uaRows = [['id' => 1, 'question_id' => 12, 'is_correct' => '0', 'answer_id' => null, 'answer_ids' => json_encode(['text' => 'my guess']),
            'question_text' => 'Q12', 'question_type' => 'open', 'question_explanation' => '', 'question_scenario' => null,
            'question_instructor_note' => '', 'question_note_visible' => '0']];
        $result = $this->createService(db: new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => 'wrong']])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),           // no other exam running on the pool
            new FakeQueryBuilder(FakeResult::fromFetchAll($uaRows)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 120, 'question_id' => 12, 'text' => 'SecretModelAnswer', 'is_correct' => '1']])),
        ]))->completeSession(710, 'alice');

        $this->assertSame([], $result['review'][0]['answers']);
        $this->assertFalse($result['review'][0]['is_correct']);
        $this->assertStringNotContainsString('SecretModelAnswer', (string)json_encode($result));
    }

    /**
     * A graded exam started on a course pool without naming the course takes the strictest level
     * of the courses containing the pool; leaving out the course id must not unlock the review.
     */
    public function testAGradedExamWithoutCourseTakesTheStrictestLevelOfThePoolsCourses(): void {
        [$session] = $this->gradedReviewFixture();
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(['course_id' => null] + $session)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => null], ['exam_review' => 'score'], ['exam_review' => 'wrong']])),
        ]);
        $result = $this->createService(db: $db)->completeSession(710, 'alice');

        $this->assertSame('score', $result['review_level']);
        $this->assertSame([], $result['review']);
        $this->assertSame('learning_course_pools', $db->issuedBuilders[1]->from['table'] ?? null);
        $this->assertNotEmpty($db->issuedBuilders[1]->joins, 'joined to the courses');
    }

    /** A pool in no course (a personal pool) keeps the full review. */
    public function testAGradedExamOnAPoolWithoutCourseKeepsTheFullReview(): void {
        [$session, $uaRows, $answers] = $this->gradedReviewFixture();
        $result = $this->createService(db: new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(['course_id' => null] + $session)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),           // no other exam running on the pool
            new FakeQueryBuilder(FakeResult::fromFetchAll($uaRows)),
            new FakeQueryBuilder(FakeResult::fromFetchAll($answers)),
        ]))->completeSession(710, 'alice');
        $this->assertSame('full', $result['review_level']);
        $this->assertSame([110], array_column($result['review'], null, 'questionId')[11]['correct_answer_ids']);
    }

    /** An unknown stored value falls back to the full review instead of failing the completion. */
    public function testUnknownReviewLevelFallsBackToFull(): void {
        [$session, $uaRows, $answers] = $this->gradedReviewFixture();
        $result = $this->createService(db: new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($session)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => 'bogus']])),
            new FakeQueryBuilder(FakeResult::fromFetchAll($uaRows)),
            new FakeQueryBuilder(FakeResult::fromFetchAll($answers)),
        ]))->completeSession(710, 'alice');
        $this->assertSame('full', $result['review_level']);
    }

    /**
     * The weakness note after a low score is built from the wrong answers and their solutions;
     * a course that withholds the answers must not hand them out through the learner's files.
     */
    public function testNoAutoNoteWhenTheCourseWithholdsTheAnswers(): void {
        $open = ['id' => 720, 'pool_id' => 42, 'course_id' => 7, 'user_id' => 'alice', 'mode' => 'exam', 'exam_kind' => null,
            'started_at' => 100, 'completed_at' => null, 'time_limit_seconds' => 0,
            'total_questions' => 4, 'correct_answers' => 1, 'attempt_no' => 1];
        $notes = $this->createMock(NoteGeneratorService::class);
        $notes->expects($this->never())->method('generateSummary');
        $streak = $this->createMock(StreakService::class);
        $streak->method('getStreak')->willReturn(['current_streak' => 0]);
        $xp = $this->createMock(XpService::class);
        $xp->method('calculateXp')->willReturn(['level' => 1]);

        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($open)),           // verifySessionOwnership
            new FakeQueryBuilder(new FakeResult(), 1),                    // set completed_at
            new FakeQueryBuilder(FakeResult::fromFetch(['completed_at' => 200] + $open)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => 'score']])),      // review level (review)
            new FakeQueryBuilder(FakeResult::fromFetch(['avg_pct' => 0])),
            new FakeQueryBuilder(new FakeResult(), 1),                    // audit event
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => 'score']])),      // review level (auto note)
        ]);
        $result = $this->createService(db: $db, streakService: $streak, xpService: $xp, noteGeneratorService: $notes)->completeSession(720, 'alice');

        $this->assertSame(25.0, $result['score_percentage']);
        $this->assertArrayNotHasKey('auto_note', $result);
        $this->assertCount(7, $db->issuedBuilders, 'the auto-note gate read the course level');
    }

    /** The same low score in a course with the full review still gets its note (TRIG-01 unchanged). */
    public function testAutoNoteStillRunsWithTheFullReview(): void {
        $open = ['id' => 721, 'pool_id' => 42, 'course_id' => 7, 'user_id' => 'alice', 'mode' => 'exam', 'exam_kind' => null,
            'started_at' => 100, 'completed_at' => null, 'time_limit_seconds' => 0,
            'total_questions' => 4, 'correct_answers' => 1, 'attempt_no' => 1];
        $notes = $this->createMock(NoteGeneratorService::class);
        $notes->expects($this->once())->method('generateSummary')->willReturn(['path' => '/Learning/note.md']);
        $streak = $this->createMock(StreakService::class);
        $streak->method('getStreak')->willReturn(['current_streak' => 0]);
        $xp = $this->createMock(XpService::class);
        $xp->method('calculateXp')->willReturn(['level' => 1]);

        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch($open)),
            new FakeQueryBuilder(new FakeResult(), 1),
            new FakeQueryBuilder(FakeResult::fromFetch(['completed_at' => 200] + $open)),
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => null]])),
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),           // no other exam running on the pool
            new FakeQueryBuilder(FakeResult::fromFetchAll([])),           // review: no answers
            new FakeQueryBuilder(FakeResult::fromFetch(['avg_pct' => 0])),
            new FakeQueryBuilder(new FakeResult(), 1),                    // audit event
            new FakeQueryBuilder(FakeResult::fromFetchAll([['exam_review' => null]])),         // review level (auto note)
        ]);
        $result = $this->createService(db: $db, streakService: $streak, xpService: $xp, noteGeneratorService: $notes)->completeSession(721, 'alice');

        $this->assertSame(['generated' => true, 'path' => '/Learning/note.md'], $result['auto_note']);
        $this->assertCount(9, $db->issuedBuilders, 'the auto-note gate read the course level');
    }

    private function createService(
        FakeDbConnection $db,
        ?QuestionMapper $questionMapper = null,
        ?AnswerMapper $answerMapper = null,
        ?PoolMapper $poolMapper = null,
        ?BadgeService $badgeService = null,
        ?StreakService $streakService = null,
        ?XpService $xpService = null,
        ?FakeCacheFactory $cacheFactory = null,
        ?CourseService $courseService = null,
        ?VideoProgressService $videoProgressService = null,
        ?LoggerInterface $logger = null,
        ?IConfig $config = null,
        ?RichFeedbackService $richFeedbackService = null,
        ?\OCP\Lock\ILockingProvider $lockingProvider = null,
        ?NoteGeneratorService $noteGeneratorService = null
    ): TrainingService {
        $questionMapper ??= $this->createMock(QuestionMapper::class);
        $answerMapper ??= $this->createMock(AnswerMapper::class);
        $poolMapper ??= $this->createMock(PoolMapper::class);
        $shareMapper = $this->createMock(PoolShareMapper::class);
        $badgeService ??= $this->createMock(BadgeService::class);
        $streakService ??= $this->createMock(StreakService::class);
        $xpService ??= $this->createMock(XpService::class);
        $cacheFactory ??= new FakeCacheFactory();
        $translationService = $this->createMock(TranslationService::class);
        $config ??= $this->createMock(IConfig::class);
        $logger ??= $this->createMock(LoggerInterface::class);
        if ($courseService === null) {
            $courseService = $this->createMock(CourseService::class);
            // Default: the pool belongs to no gated course (the gate-bypass lookup returns empty).
            $courseService->method('getGatedCourseIdsForPool')->willReturn([]);
        }
        $videoProgressService ??= $this->createMock(VideoProgressService::class);

        $translationService->method('normalizeLang')
            ->willReturnCallback(static fn(?string $lang): ?string => $lang === '' ? null : $lang);
        $translationService->method('translateQuestions')
            ->willReturnCallback(static fn(array $questions): array => $questions);
        $translationService->method('translateReviewEntries')
            ->willReturnCallback(static fn(array $entries): array => $entries);
        $config->method('getUserValue')->willReturn('');
        // logger->info() is void — no willReturn needed, mock accepts any call by default

        $lernprofilService = $this->createMock(LernprofilService::class);
        $noteGeneratorService ??= $this->createMock(NoteGeneratorService::class);
        $telosService = $this->createMock(TelosService::class);
        // Default: consent granted, so the existing auto-note (TRIG-01) path behaves as before.
        $telosService->method('hasAiConsent')->willReturn(true);

        return new TrainingService(
            $db,
            $questionMapper,
            $answerMapper,
            $poolMapper,
            $shareMapper,
            $badgeService,
            $streakService,
            $xpService,
            $cacheFactory,
            $translationService,
            $config,
            $logger,
            $courseService,
            $lernprofilService,
            $noteGeneratorService,
            $videoProgressService,
            $telosService,
            $richFeedbackService,
            null,
            null,
            $lockingProvider
        );
    }

    /**
     * Review 5.16.0 (#87): an exam start is check-then-insert, so it runs under an exclusive lock
     * per learner and pool, released also when the start fails. Before, parallel starts at the
     * last attempt all passed the checks and each inserted a counting exam.
     */
    public function testAnExamStartRunsUnderTheLearnersPoolLockAndReleasesIt(): void {
        $calls = [];
        $locks = $this->createMock(\OCP\Lock\ILockingProvider::class);
        $locks->method('acquireLock')->willReturnCallback(function (string $key, int $type) use (&$calls): void { $calls[] = ['acquire', $key, $type]; });
        $locks->method('releaseLock')->willReturnCallback(function (string $key, int $type) use (&$calls): void { $calls[] = ['release', $key, $type]; });
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, []);
        $service = $this->createService(db: new FakeDbConnection(), questionMapper: $questionMapper, poolMapper: $poolMapper, lockingProvider: $locks);

        try {
            $service->startSession(42, 'alice', null, 'exam');
            $this->fail('an empty pool starts no exam');
        } catch (\Exception $e) {
            $this->assertSame('No questions in this pool', $e->getMessage());
        }
        $key = TrainingService::examStartLockKey('alice', 42);
        $this->assertSame([
            ['acquire', $key, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE],
            ['release', $key, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE],
        ], $calls);
    }

    /** Training never takes the exam-start lock; the key fits oc_file_locks.key for any uid. */
    public function testTrainingTakesNoLockAndTheKeyFitsTheLockTable(): void {
        $locks = $this->createMock(\OCP\Lock\ILockingProvider::class);
        $locks->expects($this->never())->method('acquireLock');
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, []);
        $service = $this->createService(db: new FakeDbConnection(), questionMapper: $questionMapper, poolMapper: $poolMapper, lockingProvider: $locks);
        try {
            $service->startSession(42, 'alice', null, 'training');
        } catch (\Exception $e) {
        }
        $this->assertLessThanOrEqual(64, strlen(TrainingService::examStartLockKey(str_repeat('u', 64), PHP_INT_MAX)));
        $this->assertNotSame(TrainingService::examStartLockKey('alice', 42), TrainingService::examStartLockKey('alice', 43));
    }

    /**
     * A 20-question start on a large pool read every row of the pool twice. The draw reads the
     * columns it needs, the full rows come once and only for the drawn questions.
     */
    public function testAStartReadsFullRowsOnlyForTheDrawnQuestions(): void {
        $questions = [];
        for ($i = 1; $i <= 300; $i++) {
            $q = $this->makeQuestion($i, 42, 'Q' . $i);
            $q->setDifficulty(['easy', 'medium', 'hard'][$i % 3]);
            $q->setQuestionType($i <= 2 ? 'pbq' : 'single');
            $questions[] = $q;
        }
        $loaded = [];
        $questionMapper = $this->createMock(QuestionMapper::class);
        $questionMapper->method('findByIds')->willReturnCallback(static function (array $ids) use ($questions, &$loaded): array {
            $loaded[] = $ids;
            return array_map(static fn(int $id): Question => $questions[$id - 1], $ids);
        });
        $this->stubQuestions($questionMapper, $questions);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')->willReturn([]);
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willReturn(new \OCA\Learning\Db\Pool());
        $db = new FakeDbConnection([
            new FakeQueryBuilder(FakeResult::fromFetch(false)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(FakeResult::fromFetchOne(0)),
            new FakeQueryBuilder(new FakeResult(), 0),
            new FakeQueryBuilder(new FakeResult(), 0, 99),
        ]);

        $payload = $this->createService(db: $db, questionMapper: $questionMapper, answerMapper: $answerMapper, poolMapper: $poolMapper)
            ->startSession(42, 'alice', 20, 'exam');

        $drawn = array_column($payload['questions'], 'id');
        $this->assertSame([$drawn], $loaded, 'one read, of the drawn questions, in their order');
        $this->assertSame([1, 2], array_slice($drawn, 0, 2), 'every PBQ is in, first, in pool order');
        $buckets = array_count_values(array_map(static fn(int $id): int => $id % 3, array_slice($drawn, 2)));
        // 18 slots at 30/40/30 are 5/7/5, the one left over goes to any difficulty
        $this->assertGreaterThanOrEqual(5, $buckets[0]);
        $this->assertGreaterThanOrEqual(7, $buckets[1]);
        $this->assertGreaterThanOrEqual(5, $buckets[2]);
        $this->assertSame($drawn, array_column($payload['questions'], 'pool_position'), 'the position in the whole pool');
        $this->assertSame('Q' . $drawn[5], $payload['questions'][5]['text']);
    }

    /** Sessions stored without a question list show their whole pool, by id. */
    public function testASessionWithoutAStoredListStillShowsItsPoolById(): void {
        $questionMapper = $this->createMock(QuestionMapper::class);
        $this->stubQuestions($questionMapper, [$this->makeQuestion(12, 42, 'Later id first'), $this->makeQuestion(10, 42, 'B'), $this->makeQuestion(11, 43, 'Elsewhere')]);
        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')->willReturn([]);
        $service = $this->createService(db: new FakeDbConnection(), questionMapper: $questionMapper, answerMapper: $answerMapper);

        $rows = (new \ReflectionMethod(TrainingService::class, 'getSessionQuestionsWithAnswers'))
            ->invoke($service, ['id' => 1, 'pool_id' => 42, 'user_id' => 'alice', 'mode' => 'exam', 'question_order_json' => null]);

        $this->assertSame([10 => 2, 12 => 1], array_column($rows, 'pool_position', 'id'));
    }

    private function makeQuestion(int $id, int $poolId, string $text): Question {
        $question = new Question();
        $question->setId($id);
        $question->setPoolId($poolId);
        $question->setUserId('alice');
        $question->setText($text);
        $question->setExplanation('');
        $question->setDifficulty('easy');
        $question->setQuestionType('single');
        return $question;
    }

    private function makeAnswer(int $id, int $questionId, string $text): Answer {
        $answer = new Answer();
        $answer->setId($id);
        $answer->setQuestionId($questionId);
        $answer->setText($text);
        $answer->setIsCorrect(true);
        $answer->setPosition(1);
        return $answer;
    }
}
