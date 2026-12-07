<?php
declare(strict_types=1);

namespace OCA\Learning\Repair;

use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Upgrade-only repair of active and saved Gemini snapshots. Keep literals here: repairs must
 * remain runnable without loading app services, even when those services change in later releases.
 */
class UpdateRetiredGeminiModel implements IRepairStep {
    public const RETIRED = ['gemini-2.5-flash', 'gemini-2.0-flash', 'gemini-1.5-flash', 'gemini-1.5-pro'];
    /** Literal on purpose (repairs run before new app classes are safe to read); a test pins it to ConnectionStore::GEMINI_MODEL. */
    public const REPLACEMENT = 'gemini-3.8-flash';

    public function __construct(private IAppConfig $appConfig) {
    }

    public function getName(): string {
        return 'Replace retired Gemini default model in stored AI connections';
    }

    public function run(IOutput $output): void {
        $this->appConfig->clearCache();
        foreach ($this->appConfig->getKeys('learning') as $key) {
            if ($key !== 'ai_connection' && !str_starts_with($key, 'ai_connection_saved_gemini')) {
                continue;
            }
            // Decode objects as objects so unrelated nested values keep their JSON shape.
            $connection = json_decode($this->appConfig->getValueString('learning', $key, '', true));
            if (!$connection instanceof \stdClass || ($connection->provider ?? null) !== 'gemini'
                || !in_array($connection->model ?? null, self::RETIRED, true)) {
                continue;
            }
            $from = $connection->model;
            $connection->model = self::REPLACEMENT;
            $this->appConfig->setValueString('learning', $key,
                json_encode($connection, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            // Metadata only; do not load AuditService or emit the connection snapshot.
            $output->info(sprintf('ai_model_retired: from=%s to=%s key=%s', $from, self::REPLACEMENT, $key));
        }
    }
}
