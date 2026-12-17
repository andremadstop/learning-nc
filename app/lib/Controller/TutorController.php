<?php
declare(strict_types=1);

namespace OCA\Learning\Controller;

use OCA\Learning\Db\TutorSession;
use OCA\Learning\Db\TutorSessionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ExamLock;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\Llm\LlmConsentException;
use OCA\Learning\Service\Llm\LlmProviderException;
use OCA\Learning\Service\TelosService;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCA\Learning\Service\Tutor\TutorGuard;
use OCA\Learning\Service\Tutor\TutorSessionService;
use OCA\Learning\Service\Tutor\TutorToolService;
use OCA\Learning\Service\Tutor\TutorTurnService;
use OCA\Learning\Service\VoicePreferences;
use OCA\Learning\Service\XpService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;

#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class TutorController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private ?string $userId,
        private TutorSessionService $sessions,
        private TutorSessionMapper $mapper,
        private TutorGuard $guard,
        private TutorToolService $tools,
        private TutorTurnService $turns,
        private IConfig $config,
        private GeminiService $ai,
        private TelosService $telos,
        private IDBConnection $db,
        private CourseService $courses,
        private VoicePreferences $voice,
        private XpService $xp,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Read tutor availability without closing, creating or updating a session.
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function state(): DataResponse {
        $uid = (string)$this->userId;
        $reason = match (true) {
            $this->config->getAppValue('learning', 'tutor_enabled', 'yes') !== 'yes' => 'disabled',
            !$this->ai->isAvailable() => 'ai_unavailable',
            $uid === '' || !$this->telos->hasAiConsent($uid) => 'consent_required',
            ExamLock::activePoolIds($this->db, $uid) !== [] => 'exam_active',
            default => null,
        };
        $data = ['available' => $reason === null, 'voice' => [
            'tts_enabled' => $this->voice->getTtsEnabled($uid), 'stt_enabled' => $this->voice->getSttEnabled($uid),
            'voice_lang' => $this->voice->getVoiceLanguage($uid),
        ], 'gamification_enabled' => $this->xp->isGamificationEnabled(), 'courses' => []];
        if ($reason !== null) {
            $data['reason'] = $reason;
        } else {
            $available = $this->courses->findAll($uid);
            foreach (array_merge($available['own'], $available['enrolled']) as $course) {
                // TutorScope resolves to nothing unless Leitner is on as well: such a course would only give empty sessions.
                if (CourseService::isModeEnabledInConfig($course['mode_config'] ?? null, 'tutor')
                    && CourseService::isModeEnabledInConfig($course['mode_config'] ?? null, 'leitner')) {
                    $data['courses'][] = ['id' => (int)$course['id'], 'name' => $course['title']];
                }
            }
            $s = $this->mapper->findOpenSessionByUser($uid);
            if ($s !== null && $s->getLastActivityAt() > time() - 7200 && $this->resumable($uid, $s)) {
                $data['open_session'] = $this->turns->session($s) + ['progress' => $this->turns->state($s)['progress']];
            }
        }
        return new DataResponse($data);
    }

    /**
     * Start a tutor session in the learner's accessible scope.
     * @param int|null $courseId Course scope
     * @param int|null $poolId Pool scope
     * @param string $mode walk or focus
     * @param string|null $focusKey Objective to focus on
     * @return DataResponse<Http::STATUS_CREATED|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_LOCKED|Http::STATUS_SERVICE_UNAVAILABLE, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function start(?int $courseId = null, ?int $poolId = null, string $mode = 'walk', ?string $focusKey = null): DataResponse {
        return $this->respond(fn(string $uid): array => [
            'session' => $this->turns->session($this->sessions->start($uid, $courseId, $poolId, $mode, $focusKey)),
        ], 201);
    }

    /**
     * Resume an owned tutor session and its current card.
     * @param int $id Session ID
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_LOCKED|Http::STATUS_SERVICE_UNAVAILABLE, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function show(int $id): DataResponse {
        return $this->respond(function (string $uid) use ($id): array {
            $s = $this->sessions->get($uid, $id);
            $this->guard->assert($uid, $s, false);
            $result = ['session' => $this->turns->session($s), 'progress' => $this->turns->state($s)['progress']];
            if ($s->getCurrentQuestionId() !== null) {
                $result['card'] = $this->turns->card($uid, $s);
            }
            return $result;
        });
    }

    /**
     * Execute one deterministic tutor tool.
     * @param int $id Session ID
     * @param string $callId Client idempotency key
     * @param string $name Tool name
     * @param array<string, mixed> $args Tool arguments
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_LOCKED|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function tool(int $id, string $callId, string $name, array $args = []): DataResponse {
        return $this->respond(function (string $uid) use ($id, $callId, $name, $args): array {
            $result = $this->tools->dispatch($uid, $id, $callId, $name, $args);
            return ['ok' => true, 'name' => $name, 'callId' => $callId, 'result' => $result,
                'state' => $this->turns->state($this->sessions->get($uid, $id))];
        });
    }

    /**
     * Run a dialogue turn; grading is delegated to deterministic tools.
     * @param int $id Session ID
     * @param string $callId Client idempotency key, at most 59 characters
     * @param string $message Learner message, at most 1000 characters
     * @param list<array{role: string, text: string}> $history At most eight turns, 300 characters each
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_LOCKED|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 15, period: 60)]
    public function turn(int $id, string $callId, string $message, array $history = []): DataResponse {
        return $this->respond(fn(string $uid): array => $this->turns->turn($uid, $id, $callId, $message, $history));
    }

    /**
     * Record the learner's explicit self-assessment of an open answer.
     * @param int $id Session ID
     * @param string $verdict had_it, partly or missed
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_LOCKED|Http::STATUS_SERVICE_UNAVAILABLE, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function selfAssess(int $id, string $verdict): DataResponse {
        return $this->respond(fn(string $uid): array => $this->turns->selfAssess($uid, $id, $verdict));
    }

    /**
     * Close an owned session and return the deterministic learning summary.
     * @param int $id Session ID
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_LOCKED|Http::STATUS_SERVICE_UNAVAILABLE, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function end(int $id): DataResponse {
        return $this->respond(fn(string $uid): array => ['summary' => $this->sessions->end($uid, $id)]);
    }

    /**
     * Offer only a session the guard would let through: one whose consent epoch predates a revocation or
     * whose course/pool closed the tutor is refused with 403 on every action, and the consent dialog
     * cannot fix that. The guard writes only for an expired session or a running exam; state() has
     * ruled out both just before, so it writes only if one of them starts in between, and closing is
     * correct then anyway.
     */
    private function resumable(string $uid, TutorSession $s): bool {
        try {
            $this->guard->assert($uid, $s, false);
            return true;
        } catch (TutorDeniedException) {
            return false;
        }
    }

    /** @param 200|201 $status */
    private function respond(callable $action, int $status = 200): DataResponse {
        try {
            if ($this->userId === null || $this->userId === '') {
                throw new TutorDeniedException('consent_required', 403);
            }
            return new DataResponse($action($this->userId), $status);
        } catch (TutorDeniedException $e) {
            return new DataResponse(['ok' => false, 'error' => $e->error], $e->http);
        } catch (LlmConsentException $e) {
            return new DataResponse(['ok' => false, 'error' => 'consent_required'], 403);
        } catch (LlmProviderException $e) {
            return new DataResponse(['ok' => false, 'error' => $e->category === 'rate_limit' ? 'rate_limit' : 'ai_unavailable'],
                $e->category === 'rate_limit' ? 429 : 503);
        }
    }
}
