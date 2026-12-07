<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\RagChunk;
use OCA\Learning\Service\RagImportService;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\ChunkSearchService;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\Llm\LlmConnection;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCA\Learning\Service\Llm\LlmSession;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\RichFeedbackService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\Tutor\AnswerMatcher;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCA\Learning\Service\Tutor\TutorDirector;
use OCA\Learning\Service\Tutor\TutorGuard;
use OCA\Learning\Service\Tutor\TutorPromptBuilder;
use OCA\Learning\Service\Tutor\TutorSessionService;
use OCA\Learning\Service\Tutor\TutorToolService;
use OCA\Learning\Service\Tutor\TutorTurnService;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class TutorTurnServiceTest extends TestCase {
    private TutorSession $s;
    private TutorSessionService $sessions;
    private TutorGuard $guard;
    private TutorToolService $tools;
    private TutorPromptBuilder $prompts;
    private GeminiService $ai;
    private QuestionService $questions;
    private RichFeedbackService $feedback;
    private TutorEventMapper $events;
    private LeitnerService $leitner;
    private IDBConnection $db;
    private TutorTurnService $service;
    private ChunkSearchService $chunks;
    private array $question;

    protected function setUp(): void {
        $this->s = new TutorSession();
        $this->s->setId(9);
        $this->s->setUserId('learner');
        $this->s->setPhase('awaiting_answer');
        $this->s->setStatus('open');
        $this->s->setCurrentFormat('awaiting_answer');
        $this->s->setCurrentQuestionId(10);
        $this->s->setCurrentItemId(20);
        $this->s->setOptionOrder('[102,101]');
        $this->s->setGoalJson('{"target_cards":5}');
        $this->s->setRecentJson('[]');
        foreach (['HintsUsed', 'CardsDone', 'CardsFirstTry', 'SureTotal', 'SureCorrect', 'AttemptsOnItem'] as $name) {
            $this->s->{'set' . $name}(0);
        }
        $this->sessions = $this->createMock(TutorSessionService::class);
        $this->sessions->method('get')->with('learner', 9)->willReturn($this->s);
        $this->guard = $this->createMock(TutorGuard::class);
        $this->tools = $this->createMock(TutorToolService::class);
        $this->prompts = $this->createMock(TutorPromptBuilder::class);
        $this->ai = $this->createMock(GeminiService::class);
        $this->ai->method('resolveResponseLanguage')->willReturn('en');
        $this->questions = $this->createMock(QuestionService::class);
        $this->question = [
            'id' => 10, 'question_type' => 'single', 'pool_id' => 1, 'text' => 'Which control addresses the scenario?',
            'explanation' => 'SECRET EXPLANATION', 'answers' => [
                ['id' => 101, 'text' => 'Firewall', 'is_correct' => true],
                ['id' => 102, 'text' => 'Backup', 'is_correct' => false],
            ],
        ];
        $this->questions->method('findWithSolution')->with(10, 'learner')->willReturnCallback(fn(): array => $this->question);
        $translation = $this->createMock(TranslationService::class);
        $translation->method('translateQuestion')->willReturnCallback(static fn(array $q, string $lang): array => $q);
        $this->feedback = $this->createMock(RichFeedbackService::class);
        $this->feedback->method('forQuestion')->willReturn(['key_takeaway' => 'Filter network traffic.']);
        $this->events = $this->createMock(TutorEventMapper::class);
        $this->events->method('findBySessionAndCallId')->willReturn(null);
        $this->events->method('findBySession')->willReturn([]);
        $this->leitner = $this->createMock(LeitnerService::class);
        $this->db = $this->createMock(IDBConnection::class);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn(string $text): string => $text);
        $this->chunks = $this->createMock(ChunkSearchService::class);
        $this->service = new TutorTurnService($this->sessions, $this->guard, $this->tools, new AnswerMatcher(),
            new TutorDirector(), $this->prompts, $this->ai, $this->questions, $translation, $this->feedback,
            $this->events, $this->leitner, $this->db, $l10n, $this->chunks);
    }

    public function testSureAnswerUsesDisplayedOrderAndNeverCallsModel(): void {
        $this->ai->expects(self::never())->method('begin');
        $this->ai->expects(self::never())->method('tutorTurn');
        $this->leitner->expects(self::never())->method('recordSelfRatedReview');
        $this->tools->expects(self::once())->method('dispatch')
            ->with('learner', 9, 'turn-c1', 'check_answer', ['answer' => 'B', 'confidence' => 'sure'])
            ->willReturnCallback(function (): array {
                $this->s->setPhase('checked');
                $this->s->setLastCheckJson('{"correct":true,"confidence":"sure","rating":3}');
                return ['correct' => true, 'rating' => 3];
            });
        $this->sessions->expects(self::once())->method('appendEvent')->with($this->s, 'turn', 10, 'msg-c1',
            ['move' => 'reinforce', 'source' => 'template'], null)->willReturn(1);
        $result = $this->service->turn('learner', 9, 'c1', 'B, sicher', []);
        self::assertSame('check_answer', $result['routed_tool']['name']);
        self::assertSame('template', $result['reply']['source']);
        self::assertStringContainsString('Filter network traffic.', $result['reply']['text']);
        self::assertSame('checked', $result['state']['phase']);
    }

    public function testAnswerWithoutConfidenceAsksWithoutToolOrModel(): void {
        $this->sessions->expects(self::never())->method('appendEvent');
        $this->tools->expects(self::never())->method('dispatch');
        $this->ai->expects(self::never())->method('begin');
        $result = $this->service->turn('learner', 9, 'c1', 'B', []);
        self::assertSame('How sure are you — sure or unsure?', $result['reply']['text']);
        self::assertArrayNotHasKey('routed_tool', $result);
        self::assertSame('awaiting_answer', $this->s->getPhase());
    }

    private function model(array $result): void {
        $connection = new LlmConnection(1, true, 'gemini', '', 'https://example.test', 'test-model', false, false, null, null);
        $llm = new LlmSession($connection, 'learner', LlmPurpose::Tutor, 1);
        $begun = false;
        $this->ai->expects(self::once())->method('begin')->with('learner', LlmPurpose::Tutor)
            ->willReturnCallback(static function () use (&$begun, $llm): LlmSession { $begun = true; return $llm; });
        $this->prompts->expects(self::once())->method('build')->willReturnCallback(
            static function () use (&$begun): string { self::assertTrue($begun); return 'safe prompt'; });
        $this->ai->expects(self::once())->method('tutorTurn')->willReturn($result);
        $this->leitner->expects(self::never())->method('recordSelfRatedReview');
        $this->leitner->expects(self::never())->method('answerQuestion');
    }

    public static function fallbackReasons(): array {
        return array_map(static fn(string $reason): array => [$reason],
            ['rate_limit', 'api_error', 'bad_request', 'output_blocked', 'canary_leak']);
    }

    #[DataProvider('fallbackReasons')]
    public function testFallbackContinuesSessionWithoutFsrs(string $reason): void {
        $this->model(['text' => '', 'fallback' => true, 'reason' => $reason]);
        $result = $this->service->turn('learner', 9, 'c1', 'What is the core problem?', []);
        self::assertSame('template', $result['reply']['source']);
        self::assertSame($reason, $result['reply']['reason']);
        self::assertNotSame('', $result['reply']['text']);
        self::assertSame('open', $this->s->getStatus());
    }

    public function testUnsureIsNotMistakenForSure(): void {
        $this->model(['text' => 'Compare the controls.', 'fallback' => false]);
        $this->tools->expects(self::once())->method('dispatch')
            ->with('learner', 9, 'turn-c1', 'check_answer', ['answer' => 'B', 'confidence' => 'unsure'])
            ->willReturn(['correct' => true, 'rating' => 2]);
        $result = $this->service->turn('learner', 9, 'c1', 'B, not sure', []);
        self::assertSame('model', $result['reply']['source']);
    }

    public function testRecallAndHintRouting(): void {
        $this->s->setPhase('recall');
        $this->model(['text' => 'Now compare the options.', 'fallback' => false]);
        $this->tools->expects(self::once())->method('dispatch')
            ->with('learner', 9, 'turn-c1', 'check_answer', ['answer' => 'Restrict incoming network traffic'])
            ->willReturn(['stage' => 'recall_noted']);
        $result = $this->service->turn('learner', 9, 'c1', 'Restrict incoming network traffic', []);
        self::assertSame('recall_noted', $result['routed_tool']['result']['stage']);
    }

    public function testHintRequestTakesPrecedenceOverRecallWordCount(): void {
        $this->s->setPhase('recall');
        $this->tools->expects(self::once())->method('dispatch')->with('learner', 9, 'turn-c1', 'give_hint', [])
            ->willReturn(['text' => 'Focus on FIRST.', 'level' => 1]);
        $result = $this->service->turn('learner', 9, 'c1', 'Please help me now', []);
        self::assertSame('Focus on FIRST.', $result['reply']['text']);
    }

    public function testHintRequestRepliesWithStoredHintAndNeverCallsModel(): void {
        $this->ai->expects(self::never())->method('tutorTurn');
        $this->tools->expects(self::once())->method('dispatch')->with('learner', 9, 'turn-c1', 'give_hint', [])
            ->willReturn(['text' => 'Stored hint text.', 'level' => 2]);
        $result = $this->service->turn('learner', 9, 'c1', 'hilf mir', []);
        self::assertSame('Stored hint text.', $result['reply']['text']);
        self::assertSame('template', $result['reply']['source']);
    }

    public function testCardHidesSolutionsBeforeCheckAndOptionsDuringRecall(): void {
        $card = $this->service->card('learner', $this->s);
        self::assertSame([102, 101], array_column($card['options'], 'id'));
        self::assertArrayNotHasKey('explanation', $card);
        self::assertArrayNotHasKey('is_correct', $card['options'][0]);
        $this->s->setPhase('recall');
        self::assertArrayNotHasKey('options', $this->service->card('learner', $this->s));
    }

    public function testOpenAnswerIsHiddenUntilNeedsReview(): void {
        $this->question['question_type'] = 'open';
        $this->s->setPhase('open_input');
        $card = $this->service->card('learner', $this->s);
        self::assertArrayNotHasKey('options', $card);
        self::assertArrayNotHasKey('model_answer', $card);
        $this->s->setPhase('needs_review');
        self::assertSame('Firewall', $this->service->card('learner', $this->s)['model_answer']);
    }

    public function testMaterialUsesTurnSnapshotAndExcludesOtherStudentsForRemoteModel(): void {
        $this->s->setPhase('checked');
        $this->s->setCourseId(5);
        $this->s->setLastCheckJson('{"correct":false,"confidence":"sure"}');
        $chunk = new RagChunk();
        $chunk->setSourceType(RagImportService::SOURCE_TYPE_STUDENT);
        $chunk->setUserId('someone-else');
        $chunk->setText('PRIVATE CONTRIBUTION');
        $chunk->setSourceFile('private.pdf');
        $own = new RagChunk();
        $own->setSourceType(RagImportService::SOURCE_TYPE_STUDENT);
        $own->setUserId('learner');
        $own->setText('Own material');
        $own->setSourceFile('own.pdf');
        $begun = false;
        $llm = new LlmSession(new LlmConnection(1, true, 'gemini', '', 'https://example.test', 'test-model', false, false, null, null),
            'learner', LlmPurpose::Tutor, 1);
        $this->ai->expects(self::once())->method('begin')->willReturnCallback(
            static function () use (&$begun, $llm): LlmSession { $begun = true; return $llm; });
        $this->chunks->expects(self::once())->method('search')->with(5, $this->question['text'], 4, true)
            ->willReturnCallback(static function () use (&$begun, $chunk, $own): array {
                self::assertTrue($begun);
                return [$chunk, $own];
            });
        $this->prompts->expects(self::once())->method('build')->willReturnCallback(
            static function (string $move, array $card, bool $unlocked, array $hints, ?array $verdict, array $misconceptions, array $material): string {
                self::assertTrue($unlocked);
                self::assertCount(1, $material);
                self::assertSame('Own material', $material[0]['text']);
                self::assertSame('course_material', $material[0]['origin']);
                return 'safe prompt';
            });
        $this->ai->method('tutorTurn')->willReturn(['text' => 'Feedback.', 'fallback' => false]);
        $result = $this->service->turn('learner', 9, 'c1', 'Why is that wrong?', []);
        self::assertSame([['source' => 'own.pdf', 'chapter' => '']], $result['rag_sources']);
    }

    public function testKnowledgeFolderChunkKeepsItsOriginAndOnlyTheBasenameReachesTheLearner(): void {
        $this->s->setPhase('checked');
        $this->s->setCourseId(5);
        $this->s->setLastCheckJson('{"correct":false,"confidence":"sure"}');
        $chunk = new RagChunk();
        $chunk->setSourceType(RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER);
        $chunk->setUserId(null);
        $chunk->setKnowledgeFolderId(3);
        $chunk->setText('Excerpt from the lead\'s wiki');
        $chunk->setSourceFile('wiki.md');
        $chunk->setChapter('Zones');
        $llm = new LlmSession(new LlmConnection(1, true, 'gemini', '', 'https://example.test', 'test-model', false, false, null, null),
            'learner', LlmPurpose::Tutor, 1);
        $this->ai->method('begin')->willReturn($llm);
        $this->chunks->expects(self::once())->method('search')->with(5, $this->question['text'], 4, true)->willReturn([$chunk]);
        $this->prompts->expects(self::once())->method('build')->willReturnCallback(
            static function (string $move, array $card, bool $unlocked, array $hints, ?array $verdict, array $misconceptions, array $material): string {
                self::assertSame('knowledge_folder', $material[0]['origin']);
                self::assertSame('Excerpt from the lead\'s wiki', $material[0]['text']);
                return 'safe prompt';
            });
        $this->ai->method('tutorTurn')->willReturn(['text' => 'Feedback.', 'fallback' => false]);

        $result = $this->service->turn('learner', 9, 'c1', 'Why is that wrong?', []);

        self::assertSame([['source' => 'wiki.md', 'chapter' => 'Zones']], $result['rag_sources'], 'file base name and chapter, no folder, no path, no link');
    }

    public static function denials(): array {
        return [['exam_active', 423], ['consent_required', 403], ['ai_unavailable', 503]];
    }

    #[DataProvider('denials')]
    public function testGuardRunsBeforeAnyEffect(string $error, int $http): void {
        $this->guard->method('assert')->willThrowException(new TutorDeniedException($error, $http));
        $this->tools->expects(self::never())->method('dispatch');
        $this->ai->expects(self::never())->method('begin');
        $this->sessions->expects(self::never())->method('appendEvent');
        try {
            $this->service->turn('learner', 9, 'c1', 'B, sure', []);
            self::fail('Expected denial');
        } catch (TutorDeniedException $e) {
            self::assertSame($http, $e->http);
        }
    }

    public static function selfRatings(): array {
        return [['had_it', 0, 3], ['had_it', 1, 2], ['partly', 0, 2], ['missed', 0, 1]];
    }

    #[DataProvider('selfRatings')]
    public function testSelfAssessmentWritesOneReviewAndUpdatesCounters(string $verdict, int $hints, int $rating): void {
        $this->s->setPhase('needs_review');
        $this->s->setHintsUsed($hints);
        $this->db->expects(self::once())->method('beginTransaction');
        $this->db->expects(self::once())->method('commit');
        $this->db->expects(self::never())->method('rollBack');
        $this->sessions->expects(self::exactly(2))->method('casPhase')->willReturnCallback(
            static function (TutorSession $s, array $expected, string $phase, array $set): bool {
                self::assertContains($s->getPhase(), $expected);
                $s->setPhase($phase);
                foreach ($set as $key => $value) {
                    $setter = 'set' . str_replace(' ', '', ucwords(str_replace('_', ' ', $key)));
                    $s->$setter($value);
                }
                return true;
            });
        $this->leitner->expects(self::once())->method('recordSelfRatedReview')->with(20, 'learner', $rating, 'en')
            ->willReturn(['interval_days' => 4]);
        $this->sessions->expects(self::once())->method('appendEvent')->with($this->s, 'self_assessed', 10, null,
            ['verdict' => $verdict, 'rating' => $rating], null)->willReturn(1);
        $result = $this->service->selfAssess('learner', 9, $verdict);
        self::assertSame(['rating' => $rating, 'next_review_days' => 4], $result['result']);
        self::assertSame(1, $result['state']['progress']['cards']);
        self::assertSame('checked', $result['state']['phase']);
        try {
            $this->service->selfAssess('learner', 9, $verdict);
            self::fail('Repeated self-assessment must be refused');
        } catch (TutorDeniedException $e) {
            self::assertSame(409, $e->http);
        }
    }

    public function testReviewFailureRollsBackPhaseAndCountersWithTheReview(): void {
        $this->s->setPhase('needs_review');
        $this->sessions->method('casPhase')->willReturn(true);
        $this->leitner->method('recordSelfRatedReview')->willThrowException(new \RuntimeException('database unavailable'));
        $this->db->expects(self::once())->method('rollBack');
        $this->db->expects(self::never())->method('commit');
        $this->sessions->expects(self::never())->method('appendEvent');
        $this->expectException(\RuntimeException::class);
        $this->service->selfAssess('learner', 9, 'had_it');
    }

    public function testLostCasDoesNotWriteReview(): void {
        $this->s->setPhase('needs_review');
        $this->sessions->method('casPhase')->willReturn(false);
        $this->db->expects(self::once())->method('rollBack');
        $this->leitner->expects(self::never())->method('recordSelfRatedReview');
        $this->expectException(TutorDeniedException::class);
        $this->service->selfAssess('learner', 9, 'had_it');
    }

    public function testSelfAssessmentOutsideNeedsReviewIsConflict(): void {
        $this->db->expects(self::never())->method('beginTransaction');
        $this->leitner->expects(self::never())->method('recordSelfRatedReview');
        try {
            $this->service->selfAssess('learner', 9, 'had_it');
            self::fail('Expected conflict');
        } catch (TutorDeniedException $e) {
            self::assertSame(409, $e->http);
        }
    }

    public function testOverlongMessageIsRejectedBeforeRouting(): void {
        $this->tools->expects(self::never())->method('dispatch');
        $this->expectException(TutorDeniedException::class);
        $this->service->turn('learner', 9, 'c1', str_repeat('x', 1001), []);
    }
}
