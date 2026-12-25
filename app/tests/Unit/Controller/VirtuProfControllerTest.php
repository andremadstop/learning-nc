<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\VirtuProfController;
use OCA\Learning\Service\AiChatMemoryService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\LernplanService;
use OCA\Learning\Service\Llm\ConnectionStore;
use OCA\Learning\Service\Llm\LlmConsentException;
use OCA\Learning\Service\Llm\LlmGateway;
use OCA\Learning\Service\Llm\LlmProviderException;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCA\Learning\Service\Llm\LlmSession;
use OCA\Learning\Service\NoteGeneratorService;
use OCA\Learning\Service\PoolService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\RagContextService;
use OCA\Learning\Service\SupportTicketService;
use OCA\Learning\Service\TelosService;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

/**
 * Phase 153 Plan 03 — MIGR-01 / MIGR-02 first-touch-coercion contract.
 *
 * Asserts the rewritten VirtuProfController::getSkin() (Plan 03 Task 1)
 * uses IConfig::getUserKeys() empty-vs-non-empty as the new-vs-existing
 * user discriminator (RESEARCH.md Pattern 1):
 *
 *   1. Existing user (any pre-existing learning.* user_config key but no
 *      virtuprof_skin row) → first-touch writes 'nova' (Zero-Change-Default).
 *
 *   2. Brand-new user (zero learning.* user_config keys) → first-touch
 *      writes 'prof_lern_classic' (new-user default per v4.4.0 milestone).
 *
 *   3. User with existing virtuprof_skin row → fast path returns row value
 *      directly without scanning getUserKeys (O(1) on the row).
 *
 *   4. User whose stored row contains an orphan/dropped skin id (e.g.
 *      'einstein_v0_dropped') → normalizeSkin() falls back to 'nova'
 *      (allowlist sanitization on read).
 *
 */
#[Group('migr-01-02')]
#[AllowMockObjectsWithoutExpectations]
class VirtuProfControllerTest extends TestCase {
    /** @var IConfig&\PHPUnit\Framework\MockObject\MockObject */
    private $configMock;
    /** @var IRequest&\PHPUnit\Framework\MockObject\MockObject */
    private $requestMock;
    /** @var GeminiService&\PHPUnit\Framework\MockObject\MockObject */
    private $geminiMock;
    /** @var RagContextService&\PHPUnit\Framework\MockObject\MockObject */
    private $ragMock;
    /** @var AiChatMemoryService&\PHPUnit\Framework\MockObject\MockObject */
    private $chatMemoryMock;
    /** @var NoteGeneratorService&\PHPUnit\Framework\MockObject\MockObject */
    private $noteGenMock;
    /** @var LernplanService&\PHPUnit\Framework\MockObject\MockObject */
    private $lernplanMock;
    /** @var SupportTicketService&\PHPUnit\Framework\MockObject\MockObject */
    private $ticketMock;
    /** @var TelosService&\PHPUnit\Framework\MockObject\MockObject */
    private $telosMock;
    /** @var CourseService&\PHPUnit\Framework\MockObject\MockObject */
    private $courseMock;
    /** @var PoolService&\PHPUnit\Framework\MockObject\MockObject */
    private $poolMock;
    /** @var QuestionService&\PHPUnit\Framework\MockObject\MockObject */
    private $questionMock;
    /** @var LlmGateway&\PHPUnit\Framework\MockObject\MockObject */
    private $gatewayMock;
    /** @var IFactory&\PHPUnit\Framework\MockObject\MockObject */
    private $l10nFactoryMock;
    /** @var list<string|null> languages the controller asked the l10n factory for */
    private array $l10nLanguages = [];
    /** what LlmGateway::begin() throws; null = it returns a session */
    private ?\Throwable $beginError = null;
    /** @var list<LlmSession> sessions begin() handed out */
    private array $begun = [];

    protected function setUp(): void {
        $this->configMock = $this->createMock(IConfig::class);
        $this->requestMock = $this->createMock(IRequest::class);
        $this->geminiMock = $this->createMock(GeminiService::class);
        $this->ragMock = $this->createMock(RagContextService::class);
        $this->chatMemoryMock = $this->createMock(AiChatMemoryService::class);
        $this->noteGenMock = $this->createMock(NoteGeneratorService::class);
        $this->lernplanMock = $this->createMock(LernplanService::class);
        $this->ticketMock = $this->createMock(SupportTicketService::class);
        $this->telosMock = $this->createMock(TelosService::class);
        $this->courseMock = $this->createMock(CourseService::class);
        $this->poolMock = $this->createMock(PoolService::class);
        $this->questionMock = $this->createMock(QuestionService::class);
        $this->gatewayMock = $this->createMock(LlmGateway::class);
        // A translation that shows which language was asked for: "[fr] <source text>".
        $this->l10nFactoryMock = $this->createMock(IFactory::class);
        $this->l10nFactoryMock->method('get')->willReturnCallback(function (string $app, ?string $lang = null): IL10N {
            $this->l10nLanguages[] = $lang;
            $l = $this->createMock(IL10N::class);
            $l->method('t')->willReturnCallback(
                fn(string $text, $params = []): string => '[' . ($lang ?? 'user') . '] ' . vsprintf($text, (array)$params)
            );
            return $l;
        });
        $this->gatewayMock->method('begin')->willReturnCallback(function (?string $uid, LlmPurpose $purpose): LlmSession {
            if ($this->beginError !== null) {
                throw $this->beginError;
            }
            $session = new LlmSession(ConnectionStore::legacyGemini(true), $uid, $purpose, 0);
            $this->begun[] = $session;
            return $session;
        });
    }

    /**
     * Build a controller bound to $userId. Per-test mock returns are configured
     * before this is called so the buildStatePayload() call sees the right values.
     */
    private function makeController(string $userId): VirtuProfController {
        return new VirtuProfController(
            'learning',
            $this->requestMock,
            $this->configMock,
            $userId,
            $this->geminiMock,
            $this->ragMock,
            $this->chatMemoryMock,
            $this->noteGenMock,
            $this->lernplanMock,
            $this->ticketMock,
            $this->telosMock,
            $this->courseMock,
            $this->poolMock,
            $this->questionMock,
            $this->gatewayMock,
            $this->l10nFactoryMock
        );
    }

    /**
     * Set up the full stack of getUserValue() return values for a state-payload
     * call. Configures every key buildStatePayload() reads other than virtuprof_skin
     * (which the per-test customizes).
     *
     * @param string $virtuProfSkinReturn the value getUserValue returns for virtuprof_skin
     */
    private function configureStatePayloadReads(string $virtuProfSkinReturn): void {
        // willReturnMap: [args..., return]. Keys read by buildStatePayload + getSkin
        // (getUserValue is the only read interface; setUserValue/getUserKeys handled per-test).
        $this->configMock->method('getUserValue')->willReturnCallback(
            function (string $userId, string $appName, string $key, string $default = '') use ($virtuProfSkinReturn) {
                if ($key === 'virtuprof_skin') {
                    return $virtuProfSkinReturn;
                }
                // All other keys: return the default (no influence on skin resolution).
                return $default;
            }
        );

        // ai_enabled flag (read in isAiFeatureAvailable inside buildStatePayload)
        $this->configMock->method('getAppValue')->willReturn('no');
        $this->geminiMock->method('isAvailable')->willReturn(false);
    }

    /**
     * MIGR-01: existing user with at least one learning.* key but no
     * virtuprof_skin row → first-touch-coercion writes 'nova'.
     */
    public function testGetSkin_existingUser_resolvesNova(): void {
        $this->configureStatePayloadReads('');  // sentinel: no virtuprof_skin row

        $this->configMock->expects($this->atLeastOnce())->method('getUserKeys')
            ->with('user-A', 'learning')
            ->willReturn(['consent_ai', 'interface_language']);

        // Coercion writes nova back exactly once
        $this->configMock->expects($this->once())
            ->method('setUserValue')
            ->with('user-A', 'learning', 'virtuprof_skin', 'nova');

        $controller = $this->makeController('user-A');
        $payload = $controller->getState()->getData();

        $this->assertSame('nova', $payload['skin']);
    }

    /**
     * MIGR-02: brand-new user with zero learning.* keys → first-touch-coercion
     * writes 'prof_lern_classic'.
     */
    public function testGetSkin_newUser_resolvesProfLernClassic(): void {
        $this->configureStatePayloadReads('');  // sentinel: no virtuprof_skin row

        $this->configMock->expects($this->atLeastOnce())->method('getUserKeys')
            ->with('user-B', 'learning')
            ->willReturn([]);

        // Coercion writes prof_lern_classic back exactly once
        $this->configMock->expects($this->once())
            ->method('setUserValue')
            ->with('user-B', 'learning', 'virtuprof_skin', 'prof_lern_classic');

        $controller = $this->makeController('user-B');
        $payload = $controller->getState()->getData();

        $this->assertSame('prof_lern_classic', $payload['skin']);
    }

    /**
     * Fast path: user already has a virtuprof_skin row → return it directly,
     * never call getUserKeys (would be O(N) on keyset, regression).
     */
    public function testGetSkin_existingRow_returnsRowValueWithoutKeyScan(): void {
        $this->configureStatePayloadReads('kosmologe');

        // Fast path — no key-scan, no write
        $this->configMock->expects($this->never())->method('getUserKeys');
        $this->configMock->expects($this->never())->method('setUserValue');

        $controller = $this->makeController('user-C');
        $payload = $controller->getState()->getData();

        $this->assertSame('kosmologe', $payload['skin']);
    }

    /**
     * Allowlist sanitization: stored row contains an orphan/dropped skin id
     * (e.g. from a removed Phase) → normalizeSkin() falls back to 'nova'.
     * Fast path still applies (no key-scan, no double-write).
     */
    public function testGetSkin_orphanSkin_normalizesToNova(): void {
        $this->configureStatePayloadReads('einstein_v0_dropped');

        // Fast path — no key-scan, no coercion write
        $this->configMock->expects($this->never())->method('getUserKeys');
        $this->configMock->expects($this->never())->method('setUserValue');

        $controller = $this->makeController('user-D');
        $payload = $controller->getState()->getData();

        $this->assertSame('nova', $payload['skin']);
    }

    // ---- AUDIT HIGH-03 (consent) + HIGH-02 (RAG IDOR) ------------------------------------

    /** Enable the AI feature (admin toggle + provider available) for the chat-path tests. */
    private function enableAi(): void {
        $this->configMock->method('getAppValue')
            ->willReturnCallback(fn(string $app, string $key, string $default = ''): string
                => $key === 'ai_enabled' ? 'yes' : $default);
        $this->geminiMock->method('isAvailable')->willReturn(true);
        // getUserValue is read for language/skin etc. — return the default everywhere.
        $this->configMock->method('getUserValue')
            ->willReturnCallback(fn(string $u, string $a, string $k, string $d = ''): string => $d);
    }

    /**
     * HIGH-03: with the AI feature enabled but NO per-user consent, chat() must return
     * consent_required and never reach the LLM or RAG (no data leaves for Gemini).
     */
    public function testChatWithoutConsentIsBlocked(): void {
        $this->enableAi();
        $this->telosMock->expects($this->atLeastOnce())->method('hasAiConsent')->with('user-A')->willReturn(false);

        $this->geminiMock->expects($this->never())->method('chat');
        $this->ragMock->expects($this->never())->method('buildContext');

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', 5, 5, 5);

        $this->assertSame(403, $resp->getStatus());
        $this->assertTrue($resp->getData()['consent_required'] ?? false);
    }

    /**
     * 5.5.2: a stored but outdated consent version (non-empty) must block the chat. Before, the
     * controller checked only "not empty" and bypassed TelosService::hasAiConsent().
     */
    public function testChatWithOutdatedConsentVersionIsBlocked(): void {
        $this->enableAi();
        $this->telosMock->method('getAiConsentVersion')->willReturn('0.9-stale');
        $this->telosMock->method('hasAiConsent')->willReturn(false);

        $this->geminiMock->expects($this->never())->method('chat');
        $this->ragMock->expects($this->never())->method('buildContext');

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', 5, 5, 5);

        $this->assertSame(403, $resp->getStatus());
        $this->assertTrue($resp->getData()['consent_required'] ?? false);
    }

    /**
     * HIGH-02: a consenting user who supplies pool/course/lastWrong ids they cannot access
     * must have that context DROPPED — buildContext is never called with foreign ids, so no
     * foreign pool questions / answer keys / course chunks are loaded. Access checks throw for
     * every id here, so all three are nulled and buildContext is skipped entirely.
     */
    public function testChatDropsInaccessibleLearningContext(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);

        // No access to ANY of the supplied context ids.
        $this->courseMock->method('findById')->willThrowException(new \RuntimeException('no access'));
        $this->poolMock->method('findByIdWithShareAccess')->willThrowException(new \RuntimeException('no access'));
        $this->questionMock->method('find')->willThrowException(new \RuntimeException('no access'));

        // All context dropped → buildContext must never run (it is only called when at least
        // one id is non-null after filtering).
        $this->ragMock->expects($this->never())->method('buildContext');

        // The chat still answers generically.
        $this->chatMemoryMock->method('loadMemory')->willReturn([]);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
        $this->geminiMock->expects($this->once())->method('chat')
            ->willReturn(['answer' => 'generic', 'fallback' => false, 'reason' => '']);

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', 99, 99, 99);

        $this->assertSame(200, $resp->getStatus());
    }

    /**
     * HIGH-02 happy path: for context the user CAN access, buildContext receives the real ids
     * — the drop only removes foreign context, never legitimate learning context.
     */
    public function testChatKeepsAccessibleLearningContext(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);

        // Access granted for all ids (methods return without throwing).
        $this->courseMock->method('findById')->willReturn(['id' => 7]);
        $this->poolMock->method('findByIdWithShareAccess')->willReturn(['id' => 5]);
        $this->questionMock->method('find')->willReturn(['id' => 3]);
        $this->questionMock->method('isExamActiveOnPool')->willReturn(false); // no active exam

        // MED-10: 6th arg suppressAnswers=false when no exam is active.
        $this->ragMock->expects($this->once())->method('buildContext')
            ->with('user-A', 5, 7, 3, 'was ist ein vlan', false)
            ->willReturn(['chunks' => []]);

        $this->chatMemoryMock->method('loadMemory')->willReturn([]);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
        $this->geminiMock->method('chat')
            ->willReturn(['answer' => 'ok', 'fallback' => false, 'reason' => '']);

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', 5, 7, 3);

        $this->assertSame(200, $resp->getStatus());
    }

    /**
     * 5.7.0 review finding (HIGH, spec 3.6): an answer built from another learner's contribution
     * must not travel to an external recipient later through chat memory. The controller loads
     * the memory for the session's recipient and marks the stored answer as swarm-sourced when
     * the prompt carried another learner's contribution — from the RAG chunks or from a
     * remembered answer that was itself swarm-sourced.
     *
     * @param array<string, mixed> $ragContext
     * @param list<array{role: string, message: string, swarm: bool}> $memory
     */
    private function chatAndCaptureSwarmFlag(array $ragContext, array $memory): bool {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->poolMock->method('findByIdWithShareAccess')->willReturn(['id' => 5]);
        $this->questionMock->method('isExamActiveOnPool')->willReturn(false);
        $this->ragMock->method('buildContext')->willReturn($ragContext);
        $this->chatMemoryMock->expects($this->once())->method('loadMemory')
            ->with('user-A', $this->callback(fn (?LlmSession $s): bool => $s !== null && $s === ($this->begun[0] ?? null)))
            ->willReturn($memory);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
        $this->geminiMock->method('chat')->willReturn(['answer' => 'ok', 'fallback' => false, 'reason' => '']);
        $flag = null;
        $this->chatMemoryMock->expects($this->once())->method('saveExchange')
            ->willReturnCallback(function (string $uid, string $q, string $a, bool $swarm) use (&$flag): void {
                $flag = $swarm;
            });

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', 5);

        $this->assertSame(200, $resp->getStatus());
        $this->assertIsBool($flag);
        return $flag;
    }

    public function testAnAnswerFromAnotherLearnersChunkIsStoredAsSwarmSourced(): void {
        $this->assertTrue($this->chatAndCaptureSwarmFlag(['chunks' => [], 'others_contributions' => true], []));
    }

    public function testAnAnswerFromASwarmSourcedMemoryEntryIsStoredAsSwarmSourced(): void {
        $this->assertTrue($this->chatAndCaptureSwarmFlag(['chunks' => [], 'others_contributions' => false], [
            ['role' => 'user', 'message' => 'Frage', 'swarm' => false],
            ['role' => 'assistant', 'message' => 'Laut Bob …', 'swarm' => true],
        ]));
    }

    public function testAnAnswerWithoutSwarmSourcesIsStoredAsClean(): void {
        $this->assertFalse($this->chatAndCaptureSwarmFlag(['chunks' => [], 'others_contributions' => false], [
            ['role' => 'user', 'message' => 'Frage', 'swarm' => false],
            ['role' => 'assistant', 'message' => 'Antwort', 'swarm' => false],
        ]));
    }

    /**
     * MED-10: during an active exam on the pool, buildContext is called with
     * suppressAnswers=true so pool answer keys and the last-wrong correct answer are withheld
     * (VirtuProf cannot be used as an exam oracle).
     */
    public function testChatSuppressesAnswerContextDuringActiveExam(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->poolMock->method('findByIdWithShareAccess')->willReturn(['id' => 5]);
        $this->questionMock->expects($this->atLeastOnce())->method('isExamActiveOnPool')->with(5, 'user-A')->willReturn(true);

        $this->ragMock->expects($this->once())->method('buildContext')
            ->with('user-A', 5, null, null, 'was ist ein vlan', true) // suppressAnswers=true
            ->willReturn(['chunks' => []]);

        $this->chatMemoryMock->method('loadMemory')->willReturn([]);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
        $this->geminiMock->method('chat')
            ->willReturn(['answer' => 'ok', 'fallback' => false, 'reason' => '']);

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', 5);

        $this->assertSame(200, $resp->getStatus());
    }

    /** HIGH-03: interviewTurn (free text to Gemini) is consent-gated too. */
    public function testInterviewTurnWithoutConsentIsBlocked(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(false);

        $this->geminiMock->expects($this->never())->method('generateInterviewTurn');

        $resp = $this->makeController('user-A')->interviewTurn([['question' => 'q', 'answer' => 'a']], 2);

        $this->assertSame(403, $resp->getStatus());
        $this->assertTrue($resp->getData()['consent_required'] ?? false);
    }

    // ---- AUDIT v5.2.1 (pre-live review, finding E) — client questionContext exam-oracle guard ----

    /**
     * Build the questionContext payload shared by both finding-E tests below. When $questionId is
     * null, the key is omitted entirely (matches a real "no specific question" chat, not a
     * client-sent null) so the question-level vs. pool-level exam-check branches stay unambiguous.
     */
    private function tamperedQuestionContext(?int $questionId): array {
        $ctx = [
            'questionText' => 'Which VLAN is correct?',
            'answers' => ['10', '20'],
            'explanation' => 'VLAN 10 because...',
            'correctAnswerIndex' => 0,
            'pbqConfig' => ['correct' => ['vlan' => 10]],
        ];
        if ($questionId !== null) {
            $ctx['questionId'] = $questionId;
        }
        return $ctx;
    }

    /**
     * Assert that the questionContext GeminiService::chat() actually received (5th positional arg)
     * has the answer-bearing fields stripped, and that the hint level (6th arg) was capped to <=2.
     */
    private function expectSanitizedContextReachesGemini(): void {
        $this->geminiMock->expects($this->once())->method('chat')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->callback(function ($ctx): bool {
                    $this->assertIsArray($ctx);
                    $this->assertArrayNotHasKey('explanation', $ctx, 'explanation must not reach Gemini during an active exam');
                    $this->assertArrayNotHasKey('correctAnswerIndex', $ctx, 'correctAnswerIndex must not reach Gemini during an active exam');
                    $this->assertNull($ctx['pbqConfig'], 'pbqConfig solution must be nulled during an active exam');
                    return true;
                }),
                $this->callback(function ($hintLevel): bool {
                    $this->assertLessThanOrEqual(2, $hintLevel, 'hintLevel must be capped to 2 during an active exam');
                    return true;
                })
            )
            ->willReturn(['answer' => 'ok', 'fallback' => false, 'reason' => '']);

        $this->chatMemoryMock->method('loadMemory')->willReturn([]);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
    }

    /**
     * Question-level exam check: questionContext carries a questionId with an active exam on its
     * pool (isExamActiveForQuestion=true) → explanation/correctAnswerIndex/pbqConfig are stripped
     * from what reaches Gemini, and hintLevel is capped, even though no poolId was supplied.
     */
    public function testChatStripsAnswerBearingContextWhenExamActiveOnQuestion(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->questionMock->expects($this->atLeastOnce())->method('isExamActiveForQuestion')->with(3, 'user-A')->willReturn(true);
        $this->ragMock->expects($this->never())->method('buildContext'); // no poolId/courseId/lastWrong → no RAG context

        $this->expectSanitizedContextReachesGemini();

        $resp = $this->makeController('user-A')->chat(
            'was ist ein vlan',
            null,
            null,
            null,
            $this->tamperedQuestionContext(3),
            3
        );

        $this->assertSame(200, $resp->getStatus());
    }

    /**
     * Pool-level exam check: questionContext carries no questionId, but poolId has an active exam
     * (isExamActiveOnPool=true) → same stripping/capping applies via the elseif branch.
     */
    public function testChatStripsAnswerBearingContextWhenExamActiveOnPoolWithoutQuestionId(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->poolMock->method('findByIdWithShareAccess')->willReturn(['id' => 5]);
        $this->questionMock->expects($this->atLeastOnce())->method('isExamActiveOnPool')->with(5, 'user-A')->willReturn(true);
        $this->ragMock->method('buildContext')->willReturn(['chunks' => []]);

        $this->expectSanitizedContextReachesGemini();

        $resp = $this->makeController('user-A')->chat(
            'was ist ein vlan',
            5,
            null,
            null,
            $this->tamperedQuestionContext(null),
            3
        );

        $this->assertSame(200, $resp->getStatus());
    }

    /** @return array<string, array{?int}> */
    public static function poolIdsOfTheChat(): array {
        return ['no pool' => [null], 'another pool' => [5]];
    }

    /** The last wrong question brings its answer along, so its own pool decides about a running exam. */
    #[\PHPUnit\Framework\Attributes\DataProvider('poolIdsOfTheChat')]
    public function testChatChecksThePoolOfTheLastWrongQuestion(?int $poolId): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->poolMock->method('findByIdWithShareAccess')->willReturn(['id' => 5]);
        $this->questionMock->method('find')->willReturn(['id' => 3]);
        $this->questionMock->method('isExamActiveOnPool')->willReturn(false);
        $this->questionMock->method('isExamActiveForQuestion')->willReturnCallback(static fn (int $id): bool => $id === 3);
        $this->ragMock->expects($this->once())->method('buildContext')
            ->with('user-A', $poolId, null, 3, 'was ist ein vlan', true)
            ->willReturn(['chunks' => []]);
        $this->chatMemoryMock->method('loadMemory')->willReturn([]);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
        $this->geminiMock->method('chat')->willReturn(['answer' => 'ok', 'fallback' => false, 'reason' => '']);

        $this->assertSame(200, $this->makeController('user-A')->chat('was ist ein vlan', $poolId, null, 3)->getStatus());
    }

    // ---- 5.7.0 review finding: consent that disappears after the early check ----------------

    /** Revoked between the early check and the send: nothing left, the client must re-ask. */
    public function testChatAnswersConsentRequiredWhenTheGatewayRefusesLater(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->chatMemoryMock->method('loadMemory')->willReturn([]);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
        $this->geminiMock->method('chat')->willThrowException(new LlmConsentException());
        $this->chatMemoryMock->expects($this->never())->method('saveExchange');

        $resp = $this->makeController('user-A')->chat('was ist ein vlan');

        $this->assertSame(403, $resp->getStatus());
        $this->assertTrue($resp->getData()['consent_required'] ?? false);
    }

    public function testInterviewTurnAnswersConsentRequiredWhenTheGatewayRefusesLater(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->geminiMock->method('generateInterviewTurn')->willThrowException(new LlmConsentException());

        $resp = $this->makeController('user-A')->interviewTurn([['question' => 'q', 'answer' => 'a']], 2);

        $this->assertSame(403, $resp->getStatus());
        $this->assertTrue($resp->getData()['consent_required'] ?? false);
    }

    // ---- 5.7.0 Task B5 (review finding): the session is begun before the context is built ----

    /** RAG filters by the recipient, so it needs the session chat() will send with. */
    public function testChatBeginsBeforeTheContextAndUsesThatSessionForRagAndSend(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->courseMock->method('findById')->willReturn(['id' => 7]);
        $this->chatMemoryMock->method('loadMemory')->willReturn([]);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
        $ragSession = null;
        $this->ragMock->expects($this->once())->method('buildContext')
            ->willReturnCallback(function (...$args) use (&$ragSession): array {
                $this->assertCount(1, $this->begun, 'begin() ran before the context was built');
                $ragSession = $args[6] ?? null;
                return ['chunks' => []];
            });
        $this->geminiMock->expects($this->once())->method('chat')
            ->willReturnCallback(function (...$args) use (&$ragSession): array {
                $this->assertSame($ragSession, $args[8] ?? null, 'chat() sends with the session RAG filtered for');
                return ['answer' => 'ok', 'fallback' => false];
            });

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', null, 7);

        $this->assertSame(200, $resp->getStatus());
        $this->assertCount(1, $this->begun);
        $this->assertSame('user-A', $this->begun[0]->subjectUserId);
        $this->assertSame(LlmPurpose::Chat, $this->begun[0]->purpose);
        $this->assertSame($this->begun[0], $ragSession);
    }

    public function testChatWhoseConsentFailsAtBeginBuildsNoContext(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->courseMock->method('findById')->willReturn(['id' => 7]);
        $this->beginError = new LlmConsentException();
        $this->ragMock->expects($this->never())->method('buildContext');
        $this->geminiMock->expects($this->never())->method('chat');

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', null, 7);

        $this->assertSame(403, $resp->getStatus());
        $this->assertTrue($resp->getData()['consent_required'] ?? false);
    }

    public function testChatSwitchedOffAtBeginAnswersDisabled(): void {
        $this->enableAi();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->beginError = new LlmProviderException('disabled');
        $this->ragMock->expects($this->never())->method('buildContext');
        $this->geminiMock->expects($this->never())->method('chat');

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', null, 7);

        $this->assertSame(503, $resp->getStatus());
    }

    // ---- 5.7.0 Task B5: availability comes from the connection snapshot, not ai_enabled ------

    /**
     * 5.7.0 switches AI on through ai_connection; the 5.5 key ai_enabled stays 'no'. The
     * controller must follow the snapshot (GeminiService::isAvailable()), not the legacy key.
     */
    private function enableAiThroughSnapshotOnly(): void {
        $this->configMock->method('getAppValue')
            ->willReturnCallback(fn(string $app, string $key, string $default = ''): string
                => $key === 'ai_enabled' ? 'no' : $default);
        $this->geminiMock->method('isAvailable')->willReturn(true);
        $this->configMock->method('getUserValue')
            ->willReturnCallback(fn(string $u, string $a, string $k, string $d = ''): string => $d);
    }

    public function testInterviewTurnFollowsTheSnapshotNotTheLegacyFlag(): void {
        $this->enableAiThroughSnapshotOnly();
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->geminiMock->expects($this->once())->method('generateInterviewTurn')
            ->willReturn(['answer' => 'Was motiviert dich?', 'fallback' => false]);

        $resp = $this->makeController('user-A')->interviewTurn([['question' => 'q', 'answer' => 'a']], 2);

        $this->assertSame(200, $resp->getStatus());
    }

    public function testStateReportsAiFromTheSnapshotNotTheLegacyFlag(): void {
        $this->enableAiThroughSnapshotOnly();

        $payload = $this->makeController('user-A')->getState()->getData();

        $this->assertTrue($payload['ai_enabled']);
    }

    public function testSwitchedOffSnapshotStillDisablesEvenWithLegacyFlagOn(): void {
        $this->configMock->method('getAppValue')
            ->willReturnCallback(fn(string $app, string $key, string $default = ''): string
                => $key === 'ai_enabled' ? 'yes' : $default);
        $this->configMock->method('getUserValue')
            ->willReturnCallback(fn(string $u, string $a, string $k, string $d = ''): string => $d);
        $this->geminiMock->method('isAvailable')->willReturn(false);
        $this->geminiMock->expects($this->never())->method('generateInterviewTurn');

        $resp = $this->makeController('user-A')->interviewTurn([['question' => 'q', 'answer' => 'a']], 2);

        $this->assertSame(503, $resp->getStatus());
    }

    /** AI on, consent given, every context id accessible, and the given VirtuProf language. */
    private function enableAiForFileIntents(string $virtuProfLanguage): void {
        $this->configMock->method('getAppValue')
            ->willReturnCallback(fn(string $app, string $key, string $default = ''): string
                => $key === 'ai_enabled' ? 'yes' : $default);
        $this->geminiMock->method('isAvailable')->willReturn(true);
        $this->configMock->method('getUserValue')
            ->willReturnCallback(fn(string $u, string $a, string $k, string $d = ''): string
                => $k === 'virtuprof_language' ? $virtuProfLanguage : $d);
        $this->telosMock->method('hasAiConsent')->willReturn(true);
        $this->courseMock->method('findById')->willReturn(['id' => 7]);
        $this->poolMock->method('findByIdWithShareAccess')->willReturn(['id' => 5]);
    }

    /**
     * Audit #59: the fullscreen chip sent its label in the user's language ("Créer un résumé"),
     * which the German/English keyword match did not know, so a French user got an LLM answer
     * instead of the summary. The chip now names its intent, and the controller reads it.
     */
    public function testSummaryChipInFrenchCreatesTheSummaryThroughItsIntent(): void {
        $this->enableAiForFileIntents('fr');
        $this->noteGenMock->expects($this->once())->method('generateSummary')
            ->with('user-A', 5, 7)
            ->willReturn(['path' => '/Learning/Zusammenfassung.md']);
        $this->geminiMock->expects($this->never())->method('chat');

        $resp = $this->makeController('user-A')->chat('Créer un résumé', 5, 7, null, null, null, 'summary');

        $data = $resp->getData();
        $this->assertSame('file_created', $data['action'] ?? null);
        $this->assertSame('/Learning/Zusammenfassung.md', $data['path'] ?? null);
        // Audit #147: the confirmation is in the VirtuProf language, not fixed German
        $this->assertSame('[fr] Ich habe eine Zusammenfassung für dieses Thema erstellt und in deiner Nextcloud gespeichert.', $data['answer']);
    }

    public function testAnIntentOutsideTheWhitelistIsIgnored(): void {
        $this->enableAiForFileIntents('');
        $this->noteGenMock->expects($this->never())->method('generateSummary');
        $this->lernplanMock->expects($this->never())->method('generateWeeklyPlan');
        $this->lernplanMock->expects($this->never())->method('generateFortschritt');
        $this->ragMock->method('buildContext')->willReturn([]);
        $this->chatMemoryMock->method('loadMemory')->willReturn([]);
        $this->telosMock->method('getTelos')->willReturn(['telos' => null]);
        $this->questionMock->method('isExamActiveOnPool')->willReturn(false);
        $this->geminiMock->expects($this->once())->method('chat')
            ->willReturn(['answer' => 'llm', 'fallback' => false, 'reason' => '']);

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', 5, 7, null, null, null, 'delete_everything');

        $this->assertSame('llm', $resp->getData()['answer']);
    }

    public function testTypedGermanLearningPlanStillWorksAndAnswersInTheUserLanguage(): void {
        $this->enableAiForFileIntents('');
        $this->lernplanMock->expects($this->once())->method('generateWeeklyPlan')
            ->willReturn(['path' => '/Learning/Lernplan.md']);

        $resp = $this->makeController('user-A')->chat('bitte lernplan erstellen', null, 7);

        // no VirtuProf language set: the user's Nextcloud language (factory gets null)
        $this->assertSame([null], $this->l10nLanguages);
        $this->assertSame('[user] Ich habe deinen wöchentlichen Lernplan erstellt und in deiner Nextcloud gespeichert.', $resp->getData()['answer']);
    }

    /** Audit #147: the ticket confirmation was fixed German with a pointer to a menu learners lack. */
    public function testTicketConfirmationIsInTheVirtuProfLanguage(): void {
        $this->enableAiForFileIntents('uk');
        $ticket = new \OCA\Learning\Db\SupportTicket();
        $ticket->setId(41);
        $this->ticketMock->expects($this->once())->method('create')->willReturn($ticket);

        $resp = $this->makeController('user-A')->chat('ich möchte einen fehler melden: der timer läuft rückwärts');

        $this->assertSame(
            '[uk] Danke für deine Meldung! Ich habe ein Support-Ticket erstellt (#41). Dein Dozent oder Admin wird sich darum kümmern.',
            $resp->getData()['answer']
        );
        $this->assertSame(41, $resp->getData()['ticket_id']);
    }

    /**
     * #105: Simplified Chinese is an interface language. A language missing from
     * ALLOWED_INTERFACE_LANGUAGES is coerced to '' and the choice is lost without an error,
     * and a client that sends the Nextcloud spelling 'zh_CN' must land on the same code.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('chineseSpellings')]
    public function testSetLanguageKeepsChinese(string $sent): void {
        $this->configMock->expects($this->once())
            ->method('setUserValue')
            ->with('user-A', 'learning', 'virtuprof_language', 'zh');

        $resp = $this->makeController('user-A')->setLanguage($sent);

        $this->assertSame('zh', $resp->getData()['language']);
    }

    /** @return array<string, array{string}> */
    public static function chineseSpellings(): array {
        return ['base code' => ['zh'], 'Nextcloud locale' => ['zh_CN'], 'BCP 47' => ['zh-CN']];
    }

    /**
     * #105: the l10n catalogue file is l10n/zh_CN.json, so the factory must be asked for
     * 'zh_CN'. Asked for 'zh' it finds no file and VirtuProf answers in English.
     */
    public function testChineseVirtuProfLanguageLoadsTheZhCnCatalogue(): void {
        $this->enableAiForFileIntents('zh');
        $ticket = new \OCA\Learning\Db\SupportTicket();
        $ticket->setId(42);
        $this->ticketMock->method('create')->willReturn($ticket);

        $resp = $this->makeController('user-A')->chat('ich möchte einen fehler melden: der timer läuft rückwärts');

        $this->assertSame(['zh_CN'], $this->l10nLanguages);
        $this->assertStringStartsWith('[zh_CN] ', $resp->getData()['answer']);
    }

    /**
     * GitHub #104: AI on and consent given, but the admin switched the assistant off for
     * everyone. The server refuses; hiding the dock in the page alone would leave the chat one
     * request away.
     */
    private function switchAssistantOffWithAiOn(string $userChoice = 'yes'): void {
        $this->configMock->method('getAppValue')
            ->willReturnCallback(fn(string $app, string $key, string $default = ''): string
                => match ($key) { 'ai_enabled' => 'yes', 'virtuprof_available' => 'no', default => $default });
        $this->geminiMock->method('isAvailable')->willReturn(true);
        $this->configMock->method('getUserValue')
            ->willReturnCallback(fn(string $u, string $a, string $k, string $d = ''): string
                => $k === 'virtuprof_enabled' ? $userChoice : $d);
        $this->telosMock->method('hasAiConsent')->willReturn(true);
    }

    public function testChatIsRefusedWhileTheAdminHasTheAssistantOff(): void {
        $this->switchAssistantOffWithAiOn();
        $this->geminiMock->expects($this->never())->method('chat');
        $this->ragMock->expects($this->never())->method('buildContext');
        $this->ticketMock->expects($this->never())->method($this->anything());

        $resp = $this->makeController('user-A')->chat('was ist ein vlan', 5, 5, 5);

        $this->assertSame(403, $resp->getStatus());
        $this->assertTrue($resp->getData()['virtuprof_disabled'] ?? false);
    }

    public function testInterviewIsRefusedWhileTheAdminHasTheAssistantOff(): void {
        $this->switchAssistantOffWithAiOn();
        $this->geminiMock->expects($this->never())->method('generateInterviewTurn');

        $resp = $this->makeController('user-A')->interviewTurn([['question' => 'q', 'answer' => 'a']], 2);

        $this->assertSame(403, $resp->getStatus());
    }

    public function testStateSaysOffWhileTheAdminHasTheAssistantOff(): void {
        $this->switchAssistantOffWithAiOn('yes');

        $data = $this->makeController('user-A')->getState()->getData();

        $this->assertFalse($data['enabled']);
        $this->assertFalse($data['available']);
    }

    public function testTheUserCannotSwitchItBackOnWhileTheAdminHasItOff(): void {
        $this->switchAssistantOffWithAiOn('no');
        $this->configMock->expects($this->never())->method('setUserValue');

        $resp = $this->makeController('user-A')->setEnabled(true);

        $this->assertSame(403, $resp->getStatus());
    }

    /**
     * Deleting one's own chat history is a privacy right; it must keep working while the
     * assistant is switched off (the settings page offers it for exactly that case).
     */
    public function testChatHistoryCanStillBeDeletedWhileTheAdminHasTheAssistantOff(): void {
        $this->switchAssistantOffWithAiOn();
        $this->chatMemoryMock->expects($this->once())->method('clearMemory')->with('user-A');

        $resp = $this->makeController('user-A')->clearChatHistory();

        $this->assertSame(200, $resp->getStatus());
    }

    public function testStateFollowsTheUserWhileTheAssistantIsAvailable(): void {
        $this->enableAi();

        $data = $this->makeController('user-A')->getState()->getData();

        $this->assertTrue($data['enabled']);
        $this->assertTrue($data['available']);
    }
}
