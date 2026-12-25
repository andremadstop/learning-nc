<?php
declare(strict_types=1);

namespace OCA\Learning\Controller;

use OCA\Learning\Service\Llm\LlmConsentException;
use OCA\Learning\Service\Llm\LlmGateway;
use OCA\Learning\Service\Llm\LlmProviderException;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCA\Learning\Service\AiChatMemoryService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\LernplanService;
use OCA\Learning\Service\NoteGeneratorService;
use OCA\Learning\Service\PoolService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\RagContextService;
use OCA\Learning\Service\SupportTicketService;
use OCA\Learning\Service\TelosService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\L10N\IFactory;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;

#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class VirtuProfController extends Controller {
    // Must stay in sync with ALLOWED in src/utils/virtuprof-i18n.js and the exported
    // dictionaries in src/l10n/virtuprof-strings.js. A language missing here is silently
    // coerced to '' by normalizeInterfaceLanguage(), so the user's choice is discarded
    // without any error — 'fr' was in the frontend list but not here, which is exactly
    // that failure.
    private const ALLOWED_INTERFACE_LANGUAGES = ['', 'de', 'en', 'fr', 'ru', 'ar', 'uk', 'zh'];
    // Nextcloud locale spellings that mean an allowed code. The frontend sends the base code
    // ('zh'), but a client passing the Nextcloud language ('zh_CN') must not be discarded.
    private const INTERFACE_LANGUAGE_ALIASES = ['zh_cn' => 'zh', 'zh-cn' => 'zh'];
    // The internal code is the base code; Nextcloud's catalogue file is named by locale
    // (l10n/zh_CN.json), so the l10n factory needs the locale or it finds no file at all.
    private const L10N_CATALOGUE_CODES = ['zh' => 'zh_CN'];
    private const ALLOWED_SKINS = [
        'nova',
        'prof_lern_classic',
        'theoretiker',
        'kosmologe',
        'popularisierer',
    ];

    // MIGR-01/02 (Phase 153): First-touch-coercion via IConfig::getUserKeys()
    // existence signal. DO NOT replace with IUser::getLastLogin() — login() updates
    // lastLogin BEFORE controllers run, causing existing users to falsely look "new"
    // on their first post-deploy login → silent flip to classic = Nova-Removal-Trauma.
    // See .planning/phases/153-migration-tests-deploy-app-store/153-RESEARCH.md Pitfall 5.
    private const NEW_USER_DEFAULT_SKIN = 'prof_lern_classic';
    private const LEGACY_USER_DEFAULT_SKIN = 'nova';

    private const ALLOWED_VOICE_LANGUAGES = [
        'de-DE',
        'en-US',
        'ru-RU',
        'ar-SA',
        'tr-TR',
        'fr-FR',
        'es-ES',
        'zh-CN',
        'ja-JP',
        'ko-KR',
        'pt-BR',
        'it-IT',
        'pl-PL',
        'nl-NL',
        'uk-UA',
    ];
    private const VOICE_LANGUAGE_MAP = [
        'de' => 'de-DE',
        'en' => 'en-US',
        'ru' => 'ru-RU',
        'ar' => 'ar-SA',
        'tr' => 'tr-TR',
        'fr' => 'fr-FR',
        'es' => 'es-ES',
        'zh' => 'zh-CN',
        'ja' => 'ja-JP',
        'ko' => 'ko-KR',
        'pt' => 'pt-BR',
        'it' => 'it-IT',
        'pl' => 'pl-PL',
        'nl' => 'nl-NL',
        'uk' => 'uk-UA',
    ];

    private IConfig $config;
    private ?string $userId;
    private GeminiService $geminiService;
    private RagContextService $ragContextService;
    private AiChatMemoryService $chatMemoryService;
    private NoteGeneratorService $noteGeneratorService;
    private LernplanService $lernplanService;
    private SupportTicketService $ticketService;
    private TelosService $telosService;
    private CourseService $courseService;
    private PoolService $poolService;
    private QuestionService $questionService;
    private LlmGateway $gateway;
    private IFactory $l10nFactory;

    /** File intents a quick-suggestion chip can name directly, whatever language its text is in (audit #59). */
    private const FILE_INTENTS = ['summary', 'plan', 'progress'];

    public function __construct(
        string $appName,
        IRequest $request,
        IConfig $config,
        ?string $userId,
        GeminiService $geminiService,
        RagContextService $ragContextService,
        AiChatMemoryService $chatMemoryService,
        NoteGeneratorService $noteGeneratorService,
        LernplanService $lernplanService,
        SupportTicketService $ticketService,
        TelosService $telosService,
        CourseService $courseService,
        PoolService $poolService,
        QuestionService $questionService,
        LlmGateway $gateway,
        IFactory $l10nFactory
    ) {
        $this->gateway = $gateway;
        $this->l10nFactory = $l10nFactory;
        parent::__construct($appName, $request);
        $this->config = $config;
        $this->userId = $userId;
        $this->geminiService = $geminiService;
        $this->ragContextService = $ragContextService;
        $this->chatMemoryService = $chatMemoryService;
        $this->noteGeneratorService = $noteGeneratorService;
        $this->lernplanService = $lernplanService;
        $this->ticketService = $ticketService;
        $this->telosService = $telosService;
        $this->courseService = $courseService;
        $this->poolService = $poolService;
        $this->questionService = $questionService;
    }

    /**
     * AUDIT HIGH-03 (DSGVO): every user-triggered LLM path must confirm the per-user AI
     * consent BEFORE any data reaches Gemini — the admin ai_enabled toggle alone is NOT
     * sufficient (mirrors SummaryController's consent gate). Returns true when consent is
     * absent, in which case the caller returns a `consent_required` response.
     */
    private static function consentRequired(): DataResponse {
        return new DataResponse(['error' => 'AI consent required', 'consent_required' => true], Http::STATUS_FORBIDDEN);
    }

    private function aiConsentMissing(): bool {
        // 5.5.2: delegate to hasAiConsent() (exact current version) — "not empty" accepted outdated consent.
        return $this->userId === null
            || !$this->telosService->hasAiConsent($this->userId);
    }

    /**
     * AUDIT HIGH-02 (IDOR): the frontend supplies poolId/courseId/lastWrongQuestionId as raw
     * learning-context hints. RagContextService loads pool questions (with answers), course
     * material chunks and the last-wrong correct answer WITHOUT an access check, so a crafted
     * request could pull foreign course content and answer keys. We drop (null out) any context
     * id the user cannot access BEFORE it reaches RAG/file-intent — the chat still answers
     * generically, and dropping (vs. 403) avoids leaking which ids exist. userId-scoped context
     * (Leitner stats, weaknesses) stays safe by construction.
     *
     * @return array{0: ?int, 1: ?int, 2: ?int} filtered [poolId, courseId, lastWrongQuestionId]
     */
    private function filterAccessibleContext(?int $poolId, ?int $courseId, ?int $lastWrongQuestionId): array {
        $userId = (string)$this->userId;

        if ($courseId !== null) {
            try {
                $this->courseService->findById($courseId, $userId);
            } catch (\Throwable $e) {
                $courseId = null;
            }
        }
        if ($poolId !== null) {
            try {
                $this->poolService->findByIdWithShareAccess($poolId, $userId);
            } catch (\Throwable $e) {
                $poolId = null;
            }
        }
        if ($lastWrongQuestionId !== null) {
            try {
                $this->questionService->find($lastWrongQuestionId, $userId);
            } catch (\Throwable $e) {
                $lastWrongQuestionId = null;
            }
        }

        return [$poolId, $courseId, $lastWrongQuestionId];
    }

    /**
     * @return array{dismissed: array<int, string>, enabled: bool, available: bool, language: string, visited_tools: array<int, string>, ai_enabled: bool, tts_enabled: bool, stt_enabled: bool, bot_sounds_enabled: bool, voice_lang: string, onboarding_reminder_count: int, onboarding_declined: bool, skin: string}
     */
    private function buildStatePayload(): array {
        $dismissed = json_decode(
            $this->config->getUserValue($this->userId, 'learning', 'virtuprof_dismissed', '[]'),
            true
        );
        $visitedTools = json_decode(
            $this->config->getUserValue($this->userId, 'learning', 'visited_tools', '[]'),
            true
        );

        return [
            'dismissed' => is_array($dismissed) ? array_values($dismissed) : [],
            // GitHub #104: off for everyone when the admin switched the assistant off; the user's
            // own choice is kept underneath for when it comes back.
            'enabled' => $this->isVirtuProfAvailable()
                && $this->config->getUserValue($this->userId, 'learning', 'virtuprof_enabled', 'yes') === 'yes',
            'available' => $this->isVirtuProfAvailable(),
            'language' => $this->normalizeInterfaceLanguage(
                $this->config->getUserValue($this->userId, 'learning', 'virtuprof_language', '')
            ),
            'visited_tools' => is_array($visitedTools) ? array_values($visitedTools) : [],
            'ai_enabled' => $this->isAiFeatureAvailable(),
            'tts_enabled' => $this->getTtsEnabled(),
            'stt_enabled' => $this->getSttEnabled(),
            'bot_sounds_enabled' => $this->config->getUserValue($this->userId, 'learning', 'virtuprof_bot_sounds_enabled', 'no') === 'yes',
            'voice_lang' => $this->getVoiceLanguage(),
            'onboarding_reminder_count' => $this->getOnboardingReminderCount(),
            'onboarding_declined' => $this->config->getUserValue($this->userId, 'learning', 'onboarding_declined', 'no') === 'yes',
            'skin' => $this->getSkin(),
        ];
    }

    private function getTtsEnabled(): bool {
        return $this->config->getUserValue($this->userId, 'learning', 'virtuprof_tts_enabled', 'no') === 'yes';
    }

    private function getSttEnabled(): bool {
        return $this->config->getUserValue($this->userId, 'learning', 'virtuprof_stt_enabled', 'no') === 'yes';
    }

    private function getVoiceLanguage(): string {
        $stored = $this->normalizeVoiceLanguage(
            $this->config->getUserValue($this->userId, 'learning', 'virtuprof_voice_lang', '')
        );
        if ($stored !== '') {
            return $stored;
        }

        $contentLanguage = strtolower(trim($this->config->getUserValue($this->userId, 'learning', 'content_language', '')));
        if (isset(self::VOICE_LANGUAGE_MAP[$contentLanguage])) {
            return self::VOICE_LANGUAGE_MAP[$contentLanguage];
        }

        $interfaceLanguage = $this->normalizeInterfaceLanguage(
            $this->config->getUserValue($this->userId, 'learning', 'virtuprof_language', '')
        );
        return self::VOICE_LANGUAGE_MAP[$interfaceLanguage] ?? '';
    }

    private function getOnboardingReminderCount(): int {
        $raw = (int)$this->config->getUserValue($this->userId, 'learning', 'onboarding_reminder_count', '0');
        return max(0, min(3, $raw));
    }

    /**
     * Resolve the user's VirtuProf skin with first-touch-coercion (MIGR-01/02).
     *
     * Fast path: if a `virtuprof_skin` row exists, return it (after allowlist
     * sanitization). Existing user choices are preserved verbatim.
     *
     * Slow path (first touch only): if no row exists, peek at the user's
     * `learning.*` user_config keyset. Non-empty → user has interacted with
     * the learning app before (consent, language, telos, etc.) → resolve to
     * 'nova' (Zero-Change-Default for legacy users). Empty → brand-new account
     * → resolve to 'prof_lern_classic' (new-user default per v4.4.0 milestone).
     *
     * The resolved value is written back so subsequent reads hit the fast path
     * (O(1) on the row, not O(N) on the keyset).
     */
    private function getSkin(): string {
        // Sentinel '' means "no row exists" — distinct from any allowlisted skin id.
        $existing = $this->config->getUserValue(
            $this->userId, 'learning', 'virtuprof_skin', ''
        );
        if ($existing !== '') {
            // Fast path: existing row → return as-is (after allowlist sanitization).
            // Existing users with prior explicit choices keep that choice.
            return $this->normalizeSkin($existing);
        }
        // No row exists — apply first-touch-coercion via existence-signal.
        // Any non-empty key-set under 'learning' app means the user has interacted
        // with the learning app before (consent, language, telos, exam_date, etc.).
        // Empty key-set means a fresh account that has never touched the app.
        $existingKeys = $this->config->getUserKeys($this->userId, 'learning');
        $resolved = empty($existingKeys)
            ? self::NEW_USER_DEFAULT_SKIN     // brand-new user
            : self::LEGACY_USER_DEFAULT_SKIN; // existing user, just never picked a skin

        // Write-once so we never re-evaluate (and so subsequent reads are O(1) on the row).
        $this->config->setUserValue(
            $this->userId, 'learning', 'virtuprof_skin', $resolved
        );

        return $this->normalizeSkin($resolved);
    }

    private function normalizeInterfaceLanguage(string $language): string {
        $normalized = strtolower(trim($language));
        $normalized = self::INTERFACE_LANGUAGE_ALIASES[$normalized] ?? $normalized;
        return in_array($normalized, self::ALLOWED_INTERFACE_LANGUAGES, true) ? $normalized : '';
    }

    private function normalizeVoiceLanguage(string $language): string {
        $normalized = trim($language);
        return in_array($normalized, self::ALLOWED_VOICE_LANGUAGES, true) ? $normalized : '';
    }

    private function normalizeSkin(string $skin): string {
        return in_array($skin, self::ALLOWED_SKINS, true) ? $skin : 'nova';
    }

    /**
     * 5.7.0: switched on and usable as the connection snapshot says (GeminiService::isAvailable()
     * checks enabled, provider and key). The 5.5 key ai_enabled is no longer read: enabling AI
     * through ai_connection leaves it at 'no'.
     */
    private function isAiFeatureAvailable(): bool {
        return $this->geminiService->isAvailable();
    }

    /**
     * GitHub #104: the admin's switch for the assistant as a whole (Admin settings). Off means
     * off for every user, whatever they chose themselves; the chat and the interview refuse on
     * the server, not just in the page.
     */
    private function isVirtuProfAvailable(): bool {
        return $this->config->getAppValue('learning', 'virtuprof_available', 'yes') !== 'no';
    }

    private function virtuProfDisabledResponse(): DataResponse {
        return new DataResponse(['error' => 'VirtuProf is switched off by the administrator', 'virtuprof_disabled' => true], Http::STATUS_FORBIDDEN);
    }

    /**
     * @param array<int, mixed> $history
     * @return array<int, array{question: string, answer: string}>
     */
    private function sanitizeInterviewHistory(array $history): array {
        $sanitized = [];
        foreach (array_slice($history, 0, 10) as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $question = mb_substr(trim(strip_tags((string)($entry['question'] ?? ''))), 0, 240);
            $answer = mb_substr(trim(strip_tags((string)($entry['answer'] ?? ''))), 0, 500);
            if ($question === '' || $answer === '') {
                continue;
            }

            $sanitized[] = [
                'question' => $question,
                'answer' => $answer,
            ];
        }

        return $sanitized;
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function getState(): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        return new DataResponse($this->buildStatePayload());
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function markVisited(string $guideKey): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        $guideKey = strtolower(trim($guideKey));
        if ($guideKey === '' || !preg_match('/^[a-z0-9:_-]{1,64}$/', $guideKey)) {
            return new DataResponse(['error' => 'Invalid guide key'], Http::STATUS_BAD_REQUEST);
        }

        $visitedTools = json_decode(
            $this->config->getUserValue($this->userId, 'learning', 'visited_tools', '[]'),
            true
        );
        if (!is_array($visitedTools)) {
            $visitedTools = [];
        }

        if (!in_array($guideKey, $visitedTools, true)) {
            $visitedTools[] = $guideKey;
            $this->config->setUserValue($this->userId, 'learning', 'visited_tools', json_encode(array_values($visitedTools)));
        }

        return new DataResponse([
            'ok' => true,
            'visited_tools' => array_values($visitedTools),
        ]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function dismiss(string $triggerId): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        $triggerId = trim($triggerId);
        if ($triggerId === '') {
            return new DataResponse(['error' => 'Trigger ID is required'], Http::STATUS_BAD_REQUEST);
        }

        $dismissed = json_decode(
            $this->config->getUserValue($this->userId, 'learning', 'virtuprof_dismissed', '[]'),
            true
        );

        if (!is_array($dismissed)) {
            $dismissed = [];
        }

        if (!in_array($triggerId, $dismissed, true)) {
            $dismissed[] = $triggerId;
            $this->config->setUserValue($this->userId, 'learning', 'virtuprof_dismissed', json_encode(array_values($dismissed)));
        }

        return new DataResponse(['ok' => true, 'dismissed' => array_values($dismissed)]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function setEnabled(bool $enabled): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        if (!$this->isVirtuProfAvailable()) {
            return $this->virtuProfDisabledResponse();
        }

        $this->config->setUserValue($this->userId, 'learning', 'virtuprof_enabled', $enabled ? 'yes' : 'no');

        return new DataResponse(['ok' => true, 'enabled' => $enabled]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function setLanguage(string $language): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        $normalized = $this->normalizeInterfaceLanguage($language);

        $this->config->setUserValue($this->userId, 'learning', 'virtuprof_language', $normalized);

        return new DataResponse(['ok' => true, 'language' => $normalized]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function savePreferences(
        ?bool $ttsEnabled = null,
        ?bool $sttEnabled = null,
        ?string $voiceLang = null,
        ?int $onboardingReminderCount = null,
        ?bool $onboardingDeclined = null,
        ?string $skin = null,
        ?bool $botSoundsEnabled = null
    ): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        if ($onboardingDeclined !== null) {
            $this->config->setUserValue($this->userId, 'learning', 'onboarding_declined', $onboardingDeclined ? 'yes' : 'no');
        }
        if ($ttsEnabled !== null) {
            $this->config->setUserValue($this->userId, 'learning', 'virtuprof_tts_enabled', $ttsEnabled ? 'yes' : 'no');
        }
        if ($sttEnabled !== null) {
            $this->config->setUserValue($this->userId, 'learning', 'virtuprof_stt_enabled', $sttEnabled ? 'yes' : 'no');
        }
        if ($botSoundsEnabled !== null) {
            // audit #17: PersonalSettings sent this all along; it was dropped and never stored
            $this->config->setUserValue($this->userId, 'learning', 'virtuprof_bot_sounds_enabled', $botSoundsEnabled ? 'yes' : 'no');
        }
        if ($voiceLang !== null) {
            $this->config->setUserValue(
                $this->userId,
                'learning',
                'virtuprof_voice_lang',
                $this->normalizeVoiceLanguage($voiceLang)
            );
        }
        if ($onboardingReminderCount !== null) {
            $this->config->setUserValue(
                $this->userId,
                'learning',
                'onboarding_reminder_count',
                (string)max(0, min(3, $onboardingReminderCount))
            );
        }
        if ($skin !== null) {
            $this->config->setUserValue(
                $this->userId,
                'learning',
                'virtuprof_skin',
                $this->normalizeSkin($skin)
            );
        }

        return new DataResponse(['ok' => true] + $this->buildStatePayload());
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 15, period: 60)]
    public function interviewTurn(array $history = [], int $nextQuestionNumber = 2): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        if (!$this->isVirtuProfAvailable()) {
            return $this->virtuProfDisabledResponse();
        }

        if (!$this->isAiFeatureAvailable()) {
            return new DataResponse(['error' => 'AI feature disabled'], Http::STATUS_SERVICE_UNAVAILABLE);
        }

        // HIGH-03: interview answers are free text sent to Gemini — require per-user consent.
        if ($this->aiConsentMissing()) {
            return new DataResponse(['error' => 'AI consent required', 'consent_required' => true], Http::STATUS_FORBIDDEN);
        }

        $sanitizedHistory = $this->sanitizeInterviewHistory($history);
        if ($sanitizedHistory === []) {
            return new DataResponse(['error' => 'Interview history is required'], Http::STATUS_BAD_REQUEST);
        }

        $nextQuestionNumber = max(2, min(10, $nextQuestionNumber));
        $language = $this->normalizeInterfaceLanguage(
            $this->config->getUserValue($this->userId, 'learning', 'content_language', '')
        );
        if ($language === '') {
            $language = $this->normalizeInterfaceLanguage(
                $this->config->getUserValue($this->userId, 'learning', 'virtuprof_language', 'de')
            ) ?: 'de';
        }

        try {
            $result = $this->geminiService->generateInterviewTurn(
                $sanitizedHistory,
                $nextQuestionNumber,
                $this->userId,
                $language
            );
        } catch (LlmConsentException $e) {
            return self::consentRequired();
        }

        if (($result['reason'] ?? '') === 'rate_limit') {
            return new DataResponse(['error' => 'Rate limit exceeded'], Http::STATUS_TOO_MANY_REQUESTS);
        }
        if (($result['fallback'] ?? true) || $result['answer'] === null) {
            return new DataResponse(['error' => 'Interview turn unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
        }

        return new DataResponse([
            'answer' => $result['answer'],
            'next_question_number' => $nextQuestionNumber,
        ]);
    }

    /**
     * Return the last 20 chat memory entries for the current user (for frontend display on mount).
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function getChatHistory(): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        $entries = $this->chatMemoryService->loadRecentEntries($this->userId, 20);

        $messages = array_map(static fn($e) => [
            'role' => $e->getRole(),
            'text' => $e->getMessage(),
        ], $entries);

        return new DataResponse(['messages' => $messages]);
    }

    /**
     * Delete all chat memory for the current user (MEM-04 — privacy right).
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 5, period: 60)]
    public function clearChatHistory(): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        $this->chatMemoryService->clearMemory($this->userId);

        return new DataResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 15, period: 60)]
    public function chat(
        string $message,
        ?int $poolId = null,
        ?int $courseId = null,
        ?int $lastWrongQuestionId = null,
        ?array $questionContext = null,
        ?int $hintLevel = null,
        ?string $intent = null
    ): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        // GitHub #104: the admin switched the assistant off for everyone
        if (!$this->isVirtuProfAvailable()) {
            return $this->virtuProfDisabledResponse();
        }

        // Admin guard: AI switched on and usable (connection snapshot)
        if (!$this->isAiFeatureAvailable()) {
            return new DataResponse(['error' => 'AI feature disabled'], Http::STATUS_SERVICE_UNAVAILABLE);
        }

        // HIGH-03: per-user AI consent gate — covers this call AND the file/ticket intents below.
        if ($this->aiConsentMissing()) {
            return new DataResponse(['error' => 'AI consent required', 'consent_required' => true], Http::STATUS_FORBIDDEN);
        }

        // HIGH-02: drop learning-context ids the user cannot access before RAG/file-intent see them.
        [$poolId, $courseId, $lastWrongQuestionId] = $this->filterAccessibleContext($poolId, $courseId, $lastWrongQuestionId);

        // FILE-INTENT: detect file-creation intents before the AI call. A chip names its intent
        // explicitly; its text is the label in the user's language, which the keyword match below
        // only knows in German and English (audit #59).
        $lowerMessage = mb_strtolower($message);
        $fileIntent = in_array($intent, self::FILE_INTENTS, true) ? $intent : $this->detectFileIntent($lowerMessage);
        if ($fileIntent !== null) {
            return $this->handleFileIntent($fileIntent, $poolId, $courseId);
        }

        // TICKET-INTENT: detect bug reports, feedback, support requests
        if ($this->isTicketIntent($lowerMessage)) {
            $ticketQuestionId = $questionContext['questionId'] ?? null;
            return $this->handleTicketIntent($message, $poolId, $courseId, $ticketQuestionId);
        }

        // Sanitize questionContext if provided
        if ($questionContext !== null) {
            $questionContext['questionText'] = mb_substr(
                strip_tags((string)($questionContext['questionText'] ?? '')), 0, 500
            );
            if (!empty($questionContext['answers']) && is_array($questionContext['answers'])) {
                $questionContext['answers'] = array_map(
                    static fn($a) => mb_substr(strip_tags((string)$a), 0, 200),
                    array_slice($questionContext['answers'], 0, 8)
                );
            } else {
                $questionContext['answers'] = [];
            }
            if (isset($questionContext['explanation'])) {
                $questionContext['explanation'] = mb_substr(
                    strip_tags((string)$questionContext['explanation']), 0, 500
                );
            }
            if (isset($questionContext['questionId'])) {
                $questionContext['questionId'] = (int)$questionContext['questionId'];
            }
            if (isset($questionContext['correctAnswerIndex'])) {
                $questionContext['correctAnswerIndex'] = (int)$questionContext['correctAnswerIndex'];
            }
            // PBQ/Simulator fields
            if (isset($questionContext['questionType'])) {
                $questionContext['questionType'] = in_array($questionContext['questionType'], ['single', 'multi', 'open', 'pbq'], true)
                    ? $questionContext['questionType'] : null;
            }
            if (isset($questionContext['pbqSubtype'])) {
                $questionContext['pbqSubtype'] = in_array($questionContext['pbqSubtype'], \OCA\Learning\Service\PoolJsonFormat::PBQ_SUBTYPES, true)
                    ? $questionContext['pbqSubtype'] : null;
            }
            if (isset($questionContext['pbqConfig']) && is_array($questionContext['pbqConfig'])) {
                // Pass through but limit serialized size to 4KB for prompt budget
                $serialized = json_encode($questionContext['pbqConfig']);
                if ($serialized !== false && mb_strlen($serialized) > 4096) {
                    // Keep only essential keys for context
                    $keep = ['domain', 'terminals', 'positions', 'device_options', 'questions', 'hint', 'pins', 'scenario_type'];
                    $questionContext['pbqConfig'] = array_intersect_key($questionContext['pbqConfig'], array_flip($keep));
                }
            } else {
                $questionContext['pbqConfig'] = null;
            }
        } else {
            $questionContext = null;
        }

        // HINT: Validate and clamp hintLevel to 1-3 range
        if ($hintLevel !== null && $hintLevel > 0) {
            $hintLevel = max(1, min(3, $hintLevel));
        } else {
            $hintLevel = null;
        }

        // AUDIT v5.2.1 (pre-live review, finding E): the MED-10 RAG-answer suppression does NOT cover
        // the client-supplied questionContext. A tampered client could smuggle explanation /
        // correctAnswerIndex / pbqConfig (solution) straight into the system prompt and defeat the
        // exam-oracle guard. During an active exam on the question's pool, drop those answer-bearing
        // fields and cap the hint level so VirtuProf cannot be used as an oracle.
        if ($questionContext !== null) {
            $examActive = false;
            if (!empty($questionContext['questionId'])) {
                $examActive = $this->questionService->isExamActiveForQuestion((int)$questionContext['questionId'], (string)$this->userId);
            } elseif ($poolId !== null) {
                $examActive = $this->questionService->isExamActiveOnPool($poolId, $this->userId);
            }
            if ($examActive) {
                unset($questionContext['explanation'], $questionContext['correctAnswerIndex']);
                $questionContext['pbqConfig'] = null;
                if ($hintLevel !== null) {
                    $hintLevel = min($hintLevel, 2);
                }
            }
        }

        // Task B5: begin before any context is built. The snapshot decides what the context may
        // contain (other learners' contributions only for a local recipient), and chat() sends
        // with exactly this session.
        try {
            $session = $this->gateway->begin($this->userId, LlmPurpose::Chat);
        } catch (LlmConsentException $e) {
            return self::consentRequired();
        } catch (LlmProviderException $e) {
            // begin() throws only consent and disabled: AI was switched off after the check above
            return new DataResponse(['error' => 'AI feature disabled'], Http::STATUS_SERVICE_UNAVAILABLE);
        }

        // Build RAG context when the frontend provides learning context params
        $ragContext = [];
        if ($poolId !== null || $courseId !== null || $lastWrongQuestionId !== null) {
            // MED-10: during an active exam on the pool, withhold answer-bearing RAG context so
            // VirtuProf cannot be turned into an exam oracle (mirrors AiController::explain).
            // The last wrong question is checked by its own pool: poolId may be missing or name another.
            $suppressAnswers = ($poolId !== null
                    && $this->questionService->isExamActiveOnPool($poolId, $this->userId))
                || ($lastWrongQuestionId !== null
                    && $this->questionService->isExamActiveForQuestion($lastWrongQuestionId, (string)$this->userId));
            $ragContext = $this->ragContextService->buildContext(
                $this->userId,
                $poolId,
                $courseId,
                $lastWrongQuestionId,
                $message,
                $suppressAnswers,
                $session
            );
        }

        // MEM-01: Load persistent chat memory (last 10 entries, oldest-first). Spec 3.6: only what
        // the session's recipient may receive — no swarm-sourced answers for an external one.
        $memoryEntries = $this->chatMemoryService->loadMemory($this->userId, $session);
        // the answer is swarm-sourced when its prompt carried another learner's contribution
        $swarmSourced = !empty($ragContext['others_contributions'])
            || in_array(true, array_column($memoryEntries, 'swarm'), true);

        // Task B4 (data minimisation): the first name is no longer part of the prompt
        $telos = $this->telosService->getTelos($this->userId);
        try {
            $result = $this->geminiService->chat(
                $message,
                $this->userId,
                $ragContext,
                $memoryEntries,
                $questionContext,
                $hintLevel,
                is_array($telos['telos'] ?? null) ? $telos['telos'] : null,
                $this->isDetailedRequest($lowerMessage),
                $session
            );
        } catch (LlmConsentException $e) {
            // consent revoked or recipient changed after the early check; nothing was sent
            return self::consentRequired();
        }

        // SEC-01: invalid_input is a client error
        if (($result['reason'] ?? '') === 'invalid_input') {
            return new DataResponse(['error' => $result['error'] ?? 'Invalid input'], Http::STATUS_BAD_REQUEST);
        }

        // MEM-01/02: Persist the exchange when we got a real answer
        if (!($result['fallback'] ?? true) && $result['answer'] !== null) {
            $this->chatMemoryService->saveExchange($this->userId, $message, $result['answer'], $swarmSourced);
        }

        // RAG-TRANS: Extract deduplicated sources from RAG chunks
        $ragSources = [];
        if (!empty($ragContext['chunks'])) {
            $seen = [];
            foreach ($ragContext['chunks'] as $chunk) {
                $file = $chunk['source_file'] ?? '';
                $chapter = $chunk['chapter'] ?? null;
                $key = $file . '|' . ($chapter ?? '');
                if ($file !== '' && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $source = ['source_file' => $file];
                    if ($chapter !== null && $chapter !== '') {
                        $source['chapter'] = $chapter;
                    }
                    $ragSources[] = $source;
                }
            }
        }
        if (!empty($ragSources)) {
            $result['rag_sources'] = $ragSources;
        }

        // All other outcomes (success, fallback, rate_limit, api_error, output_blocked) → HTTP 200
        // Frontend reads 'fallback' flag to trigger FAQ matcher when answer is null
        return new DataResponse($result);
    }

    // -------------------------------------------------------------------------
    // FILE-INTENT helpers
    // -------------------------------------------------------------------------

    /**
     * The file intent a typed message asks for ('summary', 'plan', 'progress'), or null.
     * Matches German and English keywords; the chips send an explicit intent instead.
     */
    private function detectFileIntent(string $lowerMessage): ?string {
        if (!$this->isFileIntent($lowerMessage)) {
            return null;
        }
        if (str_contains($lowerMessage, 'zusammenfassung') || str_contains($lowerMessage, 'summary')) {
            return 'summary';
        }
        if (
            str_contains($lowerMessage, 'lernplan') ||
            str_contains($lowerMessage, 'wochenplan') ||
            str_contains($lowerMessage, 'learning plan')
        ) {
            return 'plan';
        }
        return 'progress';
    }

    /**
     * The app's translations in the language VirtuProf speaks to this user: the VirtuProf
     * interface language when set, otherwise the user's Nextcloud language (audit #147).
     */
    private function virtuProfL10n(): IL10N {
        $language = $this->userId !== null
            ? $this->normalizeInterfaceLanguage(
                $this->config->getUserValue($this->userId, 'learning', 'virtuprof_language', '')
            )
            : '';
        return $this->l10nFactory->get(
            'learning',
            $language !== '' ? (self::L10N_CATALOGUE_CODES[$language] ?? $language) : null
        );
    }

    /**
     * Detect whether the message is a file-creation intent.
     * Matches German and English command phrases for summary, plan, and progress intents.
     *
     * Audit #16: only explicit commands. The bare words 'lernplan', 'learning plan' and
     * 'fortschritt' matched ordinary questions ("Wie verbessere ich meinen Fortschritt bei
     * Subnetting?") and wrote a file instead of answering.
     */
    private function isFileIntent(string $lowerMessage): bool {
        $patterns = [
            'zusammenfassung erstellen',
            'zusammenfassung generieren',
            'lernplan erstellen',
            'lernplan generieren',
            'wochenplan erstellen',
            'fortschritt erstellen',
            'fortschritt anzeigen',
            'fortschritt aktualisieren',
            'create summary',
            'generate summary',
            'create learning plan',
            'generate learning plan',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lowerMessage, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isDetailedRequest(string $lowerMessage): bool {
        $patterns = [
            'erklär genauer',
            'erklaer genauer',
            'mehr details',
            'geh ins detail',
            'ausführlicher',
            'ausfuehrlicher',
            'detaillierter',
            'explain in more detail',
            'more details',
            'go deeper',
            'be more detailed',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lowerMessage, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Handle a file-creation intent ('summary', 'plan' or 'progress'): call the appropriate
     * service and return {answer, action: 'file_created', path: '/Learning/...'}. The answer is
     * in the user's VirtuProf language (audit #147).
     */
    private function handleFileIntent(string $intent, ?int $poolId, ?int $courseId): DataResponse {
        $l = $this->virtuProfL10n();
        try {
            if ($intent === 'summary') {
                // Summary requires a pool context
                if ($poolId === null) {
                    return new DataResponse([
                        'answer' => $l->t('Bitte öffne zuerst einen Pool, damit ich eine Zusammenfassung erstellen kann.'),
                        'fallback' => false,
                    ]);
                }
                $result = $this->noteGeneratorService->generateSummary($this->userId, $poolId, $courseId);
                return new DataResponse([
                    'answer' => $l->t('Ich habe eine Zusammenfassung für dieses Thema erstellt und in deiner Nextcloud gespeichert.'),
                    'action' => 'file_created',
                    'path'   => $result['path'],
                    'fallback' => false,
                ]);
            }

            if ($intent === 'plan') {
                $result = $this->lernplanService->generateWeeklyPlan($this->userId, $courseId);
                return new DataResponse([
                    'answer' => $l->t('Ich habe deinen wöchentlichen Lernplan erstellt und in deiner Nextcloud gespeichert.'),
                    'action' => 'file_created',
                    'path'   => $result['path'],
                    'fallback' => false,
                ]);
            }

            if ($intent === 'progress') {
                $result = $this->lernplanService->generateFortschritt($this->userId, $courseId);
                return new DataResponse([
                    'answer' => $l->t('Ich habe dein Fortschritts-Dashboard aktualisiert und in deiner Nextcloud gespeichert.'),
                    'action' => 'file_created',
                    'path'   => $result['path'],
                    'fallback' => false,
                ]);
            }

            // Fallback — unreachable while the callers pass one of FILE_INTENTS
            return new DataResponse([
                'answer' => $l->t('Ich konnte keinen passenden Datei-Typ für deine Anfrage bestimmen.'),
                'fallback' => false,
            ]);
        } catch (\Throwable $e) {
            return new DataResponse([
                'answer' => $l->t('Die Datei konnte leider nicht erstellt werden. Bitte versuche es später erneut.'),
                'fallback' => false,
            ]);
        }
    }

    // -------------------------------------------------------------------------
    // TICKET-INTENT helpers
    // -------------------------------------------------------------------------

    /**
     * Audit #16: only explicit requests to file a ticket. Plain problem descriptions ('geht nicht',
     * 'not working', 'ist kaputt') are what learners say about the subject matter too ("Mein Ping
     * zwischen den VLANs geht nicht") — those filed a ticket and got no answer. The same holds for
     * bare openings and nouns ('kann ich einen fehler', 'fehler gefunden', 'feedback geben',
     * 'bug report'): "Wie kann ich einen Fehler in der Subnetzmaske erkennen?" is a question.
     */
    private function isTicketIntent(string $lowerMessage): bool {
        $patterns = [
            'bug melden', 'fehler melden', 'problem melden',
            'report a bug', 'report bug',
            'ticket erstellen', 'ticket anlegen', 'support ticket',
            'feedback senden',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lowerMessage, $pattern)) {
                return true;
            }
        }
        return false;
    }

    private function handleTicketIntent(string $message, ?int $poolId, ?int $courseId, ?int $questionId = null): DataResponse {
        // Extract the actual bug description — remove the intent keywords
        $description = $message;

        $context = [];
        if ($courseId !== null) {
            $context['courseId'] = $courseId;
        }
        if ($poolId !== null) {
            $context['poolId'] = $poolId;
        }
        if ($questionId !== null) {
            $context['questionId'] = $questionId;
            $context['mode'] = 'question_error_report';
        }

        // Route question error reports to course instructor instead of admin
        $category = ($questionId !== null) ? 'course_content' : 'technical';

        try {
            $ticket = $this->ticketService->create(
                $this->userId,
                null, // auto-generated subject
                $description,
                $context,
                $category
            );

            $ticketId = $ticket->getId();
            // In the user's VirtuProf language (audit #147). The old text also pointed to a menu
            // "More options → Meine Tickets" that learners do not have.
            $answer = $this->virtuProfL10n()->t(
                'Danke für deine Meldung! Ich habe ein Support-Ticket erstellt (#%s). Dein Dozent oder Admin wird sich darum kümmern.',
                [(string)$ticketId]
            );

            return new DataResponse([
                'answer' => $answer,
                'fallback' => false,
                'ticket_id' => $ticketId,
            ]);
        } catch (\Exception $e) {
            return new DataResponse([
                'answer' => $this->virtuProfL10n()->t('Deine Meldung konnte leider nicht gespeichert werden. Bitte versuche es erneut oder wende dich direkt an deinen Dozenten.'),
                'fallback' => false,
            ]);
        }
    }
}
