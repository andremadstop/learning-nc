<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\TutorController;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Db\TutorSessionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\TelosService;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCA\Learning\Service\Tutor\TutorGuard;
use OCA\Learning\Service\Tutor\TutorSessionService;
use OCA\Learning\Service\Tutor\TutorToolService;
use OCA\Learning\Service\Tutor\TutorTurnService;
use OCA\Learning\Service\VoicePreferences;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class TutorControllerTest extends TestCase {
    private TutorSessionService $sessions;
    private TutorSessionMapper $mapper;
    private TutorGuard $guard;
    private TutorToolService $tools;
    private TutorTurnService $turns;
    private IConfig $config;
    private GeminiService $ai;
    private TelosService $telos;
    private IDBConnection $db;
    private CourseService $courses;
    private XpService $xp;
    private TutorController $controller;
    private TutorSession $s;
    private const SESSION = ['id' => 9, 'phase' => 'idle', 'goal' => ['target_cards' => 3, 'minutes' => 20]];
    private const STATE = ['phase' => 'idle', 'format' => null, 'hints_left' => 3,
        'progress' => ['cards' => 0, 'first_try' => 0, 'target_cards' => 3]];

    protected function setUp(): void {
        $this->sessions = $this->createMock(TutorSessionService::class);
        $this->mapper = $this->createMock(TutorSessionMapper::class);
        $this->guard = $this->createMock(TutorGuard::class);
        $this->tools = $this->createMock(TutorToolService::class);
        $this->turns = $this->createMock(TutorTurnService::class);
        $this->config = $this->createMock(IConfig::class);
        $this->config->method('getUserValue')->willReturnCallback(static fn(string $uid, string $app, string $key, string $default): string => $default);
        $this->ai = $this->createMock(GeminiService::class);
        $this->telos = $this->createMock(TelosService::class);
        $this->db = $this->createMock(IDBConnection::class);
        $this->courses = $this->createMock(CourseService::class);
        $this->xp = $this->createMock(XpService::class);
        $this->s = new TutorSession();
        $this->s->setId(9);
        $this->s->setUserId('learner');
        $this->s->setLastActivityAt(time());
        $this->sessions->method('get')->with('learner', 9)->willReturn($this->s);
        $this->turns->method('session')->willReturn(self::SESSION);
        $this->turns->method('state')->willReturn(self::STATE);
        $this->controller = new TutorController('learning', $this->createMock(IRequest::class), 'learner',
            $this->sessions, $this->mapper, $this->guard, $this->tools, $this->turns, $this->config,
            $this->ai, $this->telos, $this->db, $this->courses, new VoicePreferences($this->config), $this->xp);
    }

    private function exam(array $poolIds): void {
        $qb = new FakeQueryBuilder(FakeResult::fromFetchAll(
            array_map(static fn(int $id): array => ['pool_id' => $id], $poolIds),
        ));
        $this->db->method('getQueryBuilder')->willReturn($qb);
    }

    public function testStateContainsPreferencesCoursesAndOpenSessionWithoutWrites(): void {
        $this->config->method('getAppValue')->willReturn('yes');
        $this->ai->method('isAvailable')->willReturn(true);
        $this->telos->method('hasAiConsent')->willReturn(true);
        $this->exam([]);
        $this->courses->method('findAll')->willReturn(['own' => [['id' => 1, 'title' => 'Security']], 'enrolled' => []]);
        $this->mapper->method('findOpenSessionByUser')->willReturn($this->s);
        // the open session is offered only once the guard lets it through
        $this->guard->expects(self::once())->method('assert')->with('learner', $this->s, false);
        $this->sessions->expects(self::never())->method('start');
        $this->config->expects(self::never())->method('setUserValue');
        $response = $this->controller->state();
        self::assertSame(200, $response->getStatus());
        $data = $response->getData();
        self::assertTrue($data['available']);
        self::assertSame(['tts_enabled' => false, 'stt_enabled' => false, 'voice_lang' => ''], $data['voice']);
        self::assertArrayHasKey('gamification_enabled', $data);
        self::assertSame([['id' => 1, 'name' => 'Security']], $data['courses']);
        self::assertSame(9, $data['open_session']['id']);
        self::assertSame(self::STATE['progress'], $data['open_session']['progress']);
    }

    /** @return list<array{string}> */
    public static function refusedSessions(): array {
        return [['consent_required'], ['course_closed']];
    }

    #[DataProvider('refusedSessions')]
    public function testStateDoesNotOfferASessionTheGuardRefuses(string $error): void {
        // e.g. consent granted again after a revocation: the session's consent epoch is stale, and
        // offering it would send the learner into a consent dialog that cannot fix the 403.
        $this->config->method('getAppValue')->willReturn('yes');
        $this->ai->method('isAvailable')->willReturn(true);
        $this->telos->method('hasAiConsent')->willReturn(true);
        $this->exam([]);
        $this->courses->method('findAll')->willReturn(['own' => [], 'enrolled' => []]);
        $this->mapper->method('findOpenSessionByUser')->willReturn($this->s);
        $this->guard->method('assert')->willThrowException(new TutorDeniedException($error, 403));
        $this->sessions->expects(self::never())->method('end');
        $response = $this->controller->state();
        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getData()['available']);
        self::assertArrayNotHasKey('open_session', $response->getData());
    }

    public function testStateListsOnlyCoursesWithTutorAndLeitnerOn(): void {
        $this->config->method('getAppValue')->willReturn('yes');
        $this->ai->method('isAvailable')->willReturn(true);
        $this->telos->method('hasAiConsent')->willReturn(true);
        $this->exam([]);
        $this->courses->method('findAll')->willReturn(['own' => [
            ['id' => 1, 'title' => 'Both on', 'mode_config' => '{"tutor":true,"leitner":true}'],
            ['id' => 2, 'title' => 'No Leitner', 'mode_config' => '{"leitner":false}'],
            ['id' => 3, 'title' => 'No tutor', 'mode_config' => '{"tutor":false}'],
            ['id' => 4, 'title' => 'Default', 'mode_config' => null],
        ], 'enrolled' => []]);
        $this->mapper->method('findOpenSessionByUser')->willReturn(null);
        self::assertSame([['id' => 1, 'name' => 'Both on'], ['id' => 4, 'name' => 'Default']], $this->controller->state()->getData()['courses']);
    }

    public static function availability(): array {
        return [['no', true, true, [], 'disabled'], ['yes', false, true, [], 'ai_unavailable'],
            ['yes', true, false, [], 'consent_required'], ['yes', true, true, [77], 'exam_active']];
    }

    #[DataProvider('availability')]
    public function testStateDenialsAreReadOnly200(string $enabled, bool $ai, bool $consent, array $pools, string $reason): void {
        $this->config->method('getAppValue')->willReturn($enabled);
        $this->ai->method('isAvailable')->willReturn($ai);
        $this->telos->method('hasAiConsent')->willReturn($consent);
        $this->exam($pools);
        $this->guard->expects(self::never())->method('assert');
        $this->mapper->expects(self::never())->method('findOpenSessionByUser');
        $response = $this->controller->state();
        self::assertSame(200, $response->getStatus());
        self::assertFalse($response->getData()['available']);
        self::assertSame($reason, $response->getData()['reason']);
    }

    public function testStartReturns201AndGoal(): void {
        $this->sessions->expects(self::once())->method('start')->with('learner', 3, null, 'walk', null)->willReturn($this->s);
        $response = $this->controller->start(3);
        self::assertSame(201, $response->getStatus());
        self::assertSame(self::SESSION, $response->getData()['session']);
    }

    public function testForeignCourseIs404(): void {
        $this->sessions->method('start')->willThrowException(new TutorDeniedException('not_found', 404));
        $response = $this->controller->start(99);
        self::assertSame(404, $response->getStatus());
        self::assertSame(['ok' => false, 'error' => 'not_found'], $response->getData());
    }

    public function testShowIncludesCardAndProgress(): void {
        $this->s->setCurrentQuestionId(10);
        $this->guard->expects(self::once())->method('assert')->with('learner', $this->s, false);
        $this->turns->method('card')->willReturn(['questionId' => 10]);
        $data = $this->controller->show(9)->getData();
        self::assertSame(self::SESSION, $data['session']);
        self::assertSame(['questionId' => 10], $data['card']);
        self::assertSame(self::STATE['progress'], $data['progress']);
    }

    public function testToolEnvelope(): void {
        $this->tools->expects(self::once())->method('dispatch')->with('learner', 9, 'c1', 'next_card', [])->willReturn(['card' => null]);
        self::assertSame(['ok' => true, 'name' => 'next_card', 'callId' => 'c1', 'result' => ['card' => null], 'state' => self::STATE],
            $this->controller->tool(9, 'c1', 'next_card')->getData());
    }

    public function testShowMaterialEnvelopeCarriesTheUiAction(): void {
        $action = ['type' => 'show_image', 'label' => 'Picture', 'target' => ['origin' => 'course_media', 'title' => 'Picture', 'url' => '/apps/learning/x', 'alt' => 'Picture']];
        $ref = 'm' . str_repeat('a', 32);
        $this->tools->expects(self::once())->method('dispatch')->with('learner', 9, 'c2', 'show_material', ['ref' => $ref])->willReturn(['ui_action' => $action]);
        $data = $this->controller->tool(9, 'c2', 'show_material', ['ref' => $ref])->getData();
        self::assertTrue($data['ok']);
        self::assertSame($action, $data['result']['ui_action']);
    }

    public static function materialDenials(): array {
        return [['unknown_ref', 404], ['view_unavailable', 404], ['invalid_args', 400], ['rate_limited', 429]];
    }

    #[DataProvider('materialDenials')]
    public function testMaterialDenialsComeThroughAsOkFalse(string $error, int $http): void {
        $this->tools->method('dispatch')->willThrowException(new TutorDeniedException($error, $http));
        $response = $this->controller->tool(9, 'c2', 'show_material', ['ref' => 'x']);
        self::assertSame($http, $response->getStatus());
        self::assertSame(['ok' => false, 'error' => $error], $response->getData());
    }

    public function testTurnForwardsRoutedToolAndTemplate(): void {
        $body = ['reply' => ['text' => 'Correct.', 'source' => 'template'],
            'routed_tool' => ['name' => 'check_answer', 'result' => ['rating' => 3]], 'state' => self::STATE, 'rag_sources' => []];
        $this->turns->expects(self::once())->method('turn')->with('learner', 9, 'c1', 'B, sicher', [])->willReturn($body);
        self::assertSame($body, $this->controller->turn(9, 'c1', 'B, sicher')->getData());
    }

    public static function deniedEndpoints(): array {
        $rows = [];
        foreach (['tool', 'turn'] as $method) {
            foreach ([['exam_active', 423], ['consent_required', 403], ['ai_unavailable', 503]] as [$error, $http]) {
                $rows[] = [$method, $error, $http];
            }
        }
        return $rows;
    }

    #[DataProvider('deniedEndpoints')]
    public function testToolAndTurnDenials(string $method, string $error, int $http): void {
        if ($method === 'tool') {
            $this->tools->method('dispatch')->willThrowException(new TutorDeniedException($error, $http));
            $response = $this->controller->tool(9, 'c1', 'next_card');
        } else {
            $this->turns->method('turn')->willThrowException(new TutorDeniedException($error, $http));
            $response = $this->controller->turn(9, 'c1', 'B, sicher');
        }
        self::assertSame($http, $response->getStatus());
        self::assertSame(['ok' => false, 'error' => $error], $response->getData());
    }

    public function testSelfAssessmentEnvelope(): void {
        $body = ['result' => ['rating' => 3, 'next_review_days' => 4], 'state' => self::STATE];
        $this->turns->method('selfAssess')->with('learner', 9, 'had_it')->willReturn($body);
        self::assertSame($body, $this->controller->selfAssess(9, 'had_it')->getData());
    }

    public function testSelfAssessmentWrongPhaseIs409(): void {
        $this->turns->method('selfAssess')->willThrowException(new TutorDeniedException('already_checked', 409));
        self::assertSame(409, $this->controller->selfAssess(9, 'had_it')->getStatus());
    }

    public static function voiceLanguages(): array {
        return [['fr-FR', 'de', 'en', 'fr-FR'], ['', 'tr', 'de', 'tr-TR'],
            ['invalid', '', 'zh_CN', 'zh-CN'], ['', '', 'tr', ''], ['', '', 'uk', 'uk-UA']];
    }

    #[DataProvider('voiceLanguages')]
    public function testVoicePreferencesPreserveExistingKeysAndFallbacks(string $stored, string $content, string $interface, string $expected): void {
        $config = $this->createMock(IConfig::class);
        $values = ['virtuprof_voice_lang' => $stored, 'content_language' => $content, 'virtuprof_language' => $interface,
            'virtuprof_tts_enabled' => 'yes', 'virtuprof_stt_enabled' => 'no'];
        $config->method('getUserValue')->willReturnCallback(
            static fn(string $uid, string $app, string $key, string $default): string => $values[$key] ?? $default);
        $config->expects(self::never())->method('setUserValue');
        $voice = new VoicePreferences($config);
        self::assertSame($expected, $voice->getVoiceLanguage('learner'));
        self::assertTrue($voice->getTtsEnabled('learner'));
        self::assertFalse($voice->getSttEnabled('learner'));
    }

    public function testEndSummary(): void {
        $summary = ['cards' => 5, 'first_try' => 3, 'calibration' => 0.75, 'sure_correct' => 3, 'sure_total' => 4,
            'new_misconceptions' => 1, 'resolved_misconceptions' => 0, 'mastery' => [], 'due_tomorrow' => 2];
        $this->sessions->expects(self::once())->method('end')->with('learner', 9)->willReturn($summary);
        self::assertSame(['summary' => $summary], $this->controller->end(9)->getData());
    }
}
