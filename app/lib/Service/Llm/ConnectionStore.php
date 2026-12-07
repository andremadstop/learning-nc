<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Llm;

use OCA\Learning\Service\AuditService;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Reads and writes the connection snapshot `ai_connection` (spec 2.3).
 *
 * - load(): one read of `ai_connection`; only if it is missing, the snapshot is derived from the 5.5
 *   keys (ai_provider, ai_enabled, ai_ollama_url, ai_ollama_model), so neither a fresh install
 *   nor an upgrade needs a repair step to keep working. An empty ai_provider meant the removed
 *   TaskProcessing path and becomes `disabled`. Anything unreadable fails closed to `disabled`.
 * - isEnabledNow(): drops the per-process app config cache first, because the gateway uses it
 *   right before sending and a long-running job must see an admin switching AI off.
 * - refresh(): drops that cache, so the next load() reads what is stored. The gateway calls it
 *   before it takes a session snapshot: in a long-running process (the weekly job) the cache can
 *   still hold a recipient the admin has replaced in another process.
 * - save(): one write of the whole snapshot, plus a copy per provider+preset so switching back
 *   restores the old settings; values are never inherited by another backend.
 * - Provider scope: Gemini, Ollama and openai_compatible (any OpenAI-compatible gateway the
 *   admin points the form at) can be selected; the anthropic adapter stays in the code for a
 *   later release, and save() refuses it while load() reads a stored one as disabled.
 */
class ConnectionStore {
    public const APP = 'learning';
    public const KEY = 'ai_connection';
    public const SAVED_PREFIX = 'ai_connection_saved_';
    /** Providers an admin can switch on in this release; anthropic arrives later. */
    public const SELECTABLE_PROVIDERS = ['gemini', 'ollama', 'openai_compatible', 'disabled'];

    /** The 5.5 GeminiProvider endpoint and model; the migrated key is bound to exactly this. */
    public const GEMINI_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';
    /** Best-quality model Google labels "Stable" (docs 2026-12-07); gemini-4-carbon carries no stable label yet. */
    public const GEMINI_MODEL = 'gemini-3.8-flash';
    /** An admin-chosen Gemini model id; one path segment, never a path, query or fragment. */
    public const GEMINI_MODEL_PATTERN = '/^gemini-[a-z0-9.\-]{1,48}$/';
    public const LEGACY_OLLAMA_URL = 'http://localhost:11434';
    public const LEGACY_OLLAMA_MODEL = 'llama3';

    public function __construct(
        private IAppConfig $appConfig,
        private AuditService $auditService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The Gemini connection the 5.5 configuration described. Single source for the legacy
     * derivation and the key migration, so both compute the same connection fingerprint.
     */
    public static function legacyGemini(bool $enabled, string $model = ''): LlmConnection {
        $model = trim($model);
        if ($model === '') {
            $model = self::GEMINI_MODEL;
        } elseif (preg_match(self::GEMINI_MODEL_PATTERN, $model) !== 1) {
            throw new \InvalidArgumentException('Gemini model id must look like gemini-3.8-flash');
        }
        // The model is deliberately not part of the connection or recipient fingerprint, so
        // choosing another Gemini model keeps stored keys and user consent valid.
        return LlmConnection::fromArray([
            'enabled' => $enabled,
            'provider' => 'gemini',
            'baseUrl' => self::GEMINI_BASE_URL,
            'model' => $model,
        ]);
    }

    /**
     * The connection the 5.5 keys describe (ai_provider, ai_enabled, ai_ollama_url,
     * ai_ollama_model). Single mapping for the legacy derivation and the 5.5 admin form, so both
     * compute the same fingerprint. Anything but gemini/ollama/openai_compatible is disabled.
     *
     * @throws \InvalidArgumentException for an endpoint URL or model that is not a valid connection (incl. a Gemini model id outside GEMINI_MODEL_PATTERN)
     */
    public static function fromLegacyValues(string $provider, bool $enabled, string $ollamaUrl, string $ollamaModel, bool $allowInternalNetwork = false, string $geminiModel = ''): LlmConnection {
        $provider = strtolower(trim($provider));
        if ($provider === 'gemini') {
            return self::legacyGemini($enabled, $geminiModel);
        }
        if ($provider === 'ollama') {
            $url = trim($ollamaUrl);
            $model = trim($ollamaModel);
            return LlmConnection::fromArray([
                'enabled' => $enabled,
                'provider' => 'ollama',
                'baseUrl' => $url !== '' ? $url : self::LEGACY_OLLAMA_URL,
                'model' => $model !== '' ? $model : self::LEGACY_OLLAMA_MODEL,
                // 5.5 connected to the configured host without an internal-network gate.
                'allowInternalNetwork' => true,
                // A URL does not prove local processing; the admin confirms it explicitly.
                'processingLocal' => false,
            ]);
        }
        if ($provider === 'openai_compatible') {
            // The form's endpoint/model fields carry the OpenAI-compatible base URL and model.
            // preset 'custom' names any gateway (DeepSeek, MiMo, a self-hosted proxy) and keeps
            // the consented recipient bound to exactly the host the admin entered. Unlike the
            // Ollama URL this is usually a cloud endpoint, so the internal network stays closed
            // unless the admin opts in (spec 5.3): without the opt-in only https is accepted and
            // TargetGuard refuses a host that resolves to a LAN address (DNS rebinding), so the
            // API key and user data never go out in plain http or to an unexpected internal host.
            // No local-processing claim: the data leaves the instance unless the endpoint really
            // is the admin's own server.
            return LlmConnection::fromArray([
                'enabled' => $enabled,
                'provider' => 'openai_compatible',
                'preset' => 'custom',
                'baseUrl' => trim($ollamaUrl),
                'model' => trim($ollamaModel),
                'allowInternalNetwork' => $allowInternalNetwork,
                'processingLocal' => false,
            ]);
        }
        return self::disabled();
    }

    /** True once ai_connection exists; until then load() derives the snapshot from the 5.5 keys. */
    public function hasSnapshot(): bool {
        return $this->appConfig->hasKey(self::APP, self::KEY, null);
    }

    /**
     * The 5.5 admin form changed the legacy keys. Without a snapshot they stay the source and
     * nothing is written. With one, the snapshot follows whenever what the form can express
     * (on/off, provider, endpoint, model, internal-network opt-in) differs; otherwise it is kept as it is, including
     * settings the old form cannot show (processingLocal, rev).
     */
    public function adoptLegacySettings(LlmConnection $fromForm, string $adminUid): void {
        if (!$this->hasSnapshot()) {
            return;
        }
        $current = $this->load();
        if (self::formView($current) === self::formView($fromForm)) {
            return;
        }
        $this->save($fromForm, $adminUid);
    }

    /** @return array{0: bool, 1: string, 2: string, 3: string, 4: bool} */
    private static function formView(LlmConnection $c): array {
        if ($c->provider === 'disabled') {
            return [false, 'disabled', '', '', false];
        }
        return [$c->enabled, $c->provider, rtrim($c->baseUrl, '/'), $c->model, $c->allowInternalNetwork];
    }

    public function load(): LlmConnection {
        // Only a missing snapshot falls back to the 5.5 keys. An existing but empty (or lazily
        // stored, hence unreadable here) value is broken and fails closed like invalid JSON.
        if (!$this->appConfig->hasKey(self::APP, self::KEY, null)) {
            return $this->deriveFromLegacy();
        }
        $raw = $this->appConfig->getValueString(self::APP, self::KEY, '');
        if ($raw === '') {
            $this->logger->warning('ai_connection is empty; AI is treated as disabled', ['app' => self::APP]);
            return self::disabled();
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->logger->warning('ai_connection is not valid JSON; AI is treated as disabled', ['app' => self::APP]);
            return self::disabled();
        }
        try {
            $c = LlmConnection::fromArray($data);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('ai_connection is invalid; AI is treated as disabled: ' . $e->getMessage(), ['app' => self::APP]);
            return self::disabled();
        }
        if (!in_array($c->provider, self::SELECTABLE_PROVIDERS, true)) {
            $this->logger->warning('ai_connection names a provider that is not available in this release; AI is treated as disabled', ['app' => self::APP]);
            return self::disabled();
        }
        return $c;
    }

    public function refresh(): void {
        $this->appConfig->clearCache();
    }

    public function isEnabledNow(): bool {
        $this->refresh();
        $c = $this->load();
        return $c->enabled && $c->provider !== 'disabled';
    }

    /**
     * @throws \InvalidArgumentException for a provider that is not selectable in this release
     */
    public function save(LlmConnection $c, string $adminUid): void {
        if (!in_array($c->provider, self::SELECTABLE_PROVIDERS, true)) {
            throw new \InvalidArgumentException('Provider ' . $c->provider . ' is not available in this release');
        }
        $rev = max($this->load()->rev, $c->rev) + 1;
        $stored = LlmConnection::fromArray(array_merge($c->toArray(), ['rev' => $rev]));
        $json = json_encode($stored->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->appConfig->setValueString(self::APP, self::KEY, $json);
        if ($stored->provider !== 'disabled') {
            $this->appConfig->setValueString(self::APP, self::SAVED_PREFIX . $stored->provider . '_' . $stored->preset, $json);
        }

        $recipient = (new LlmSession($stored, null, LlmPurpose::AdminTest))->recipient();
        $this->auditService->logEvent('ai_connection_changed', $adminUid, [
            'rev' => $stored->rev,
            'enabled' => $stored->enabled,
            'provider' => $stored->provider,
            'preset' => $stored->preset,
            'recipient' => $recipient->name,
            'connection_fp' => substr($stored->connectionFingerprint(), 0, 12),
            'recipient_fp' => substr($stored->recipientFingerprint(), 0, 12),
        ]);
    }

    private function deriveFromLegacy(): LlmConnection {
        try {
            return self::fromLegacyValues(
                $this->appConfig->getValueString(self::APP, 'ai_provider', ''),
                $this->appConfig->getValueString(self::APP, 'ai_enabled', 'no') === 'yes',
                $this->appConfig->getValueString(self::APP, 'ai_ollama_url', ''),
                $this->appConfig->getValueString(self::APP, 'ai_ollama_model', ''),
                $this->appConfig->getValueString(self::APP, 'ai_allow_internal_network', 'no') === 'yes',
                $this->appConfig->getValueString(self::APP, 'ai_gemini_model', ''),
            );
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Legacy AI configuration is invalid; AI is treated as disabled: ' . $e->getMessage(), ['app' => self::APP]);
            return self::disabled();
        }
    }

    private static function disabled(): LlmConnection {
        return LlmConnection::fromArray(['provider' => 'disabled']);
    }
}
