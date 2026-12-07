<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCP\IConfig;

class VoicePreferences {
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

    public function __construct(private IConfig $config) {
    }

    public function getTtsEnabled(string $userId): bool {
        return $this->config->getUserValue($userId, 'learning', 'virtuprof_tts_enabled', 'no') === 'yes';
    }

    public function getSttEnabled(string $userId): bool {
        return $this->config->getUserValue($userId, 'learning', 'virtuprof_stt_enabled', 'no') === 'yes';
    }

    public function getVoiceLanguage(string $userId): string {
        $stored = $this->normalizeVoiceLanguage(
            $this->config->getUserValue($userId, 'learning', 'virtuprof_voice_lang', '')
        );
        if ($stored !== '') {
            return $stored;
        }

        $contentLanguage = strtolower(trim($this->config->getUserValue($userId, 'learning', 'content_language', '')));
        if (isset(self::VOICE_LANGUAGE_MAP[$contentLanguage])) {
            return self::VOICE_LANGUAGE_MAP[$contentLanguage];
        }

        $interfaceLanguage = strtolower(trim($this->config->getUserValue($userId, 'learning', 'virtuprof_language', '')));
        $interfaceLanguage = ['zh_cn' => 'zh', 'zh-cn' => 'zh'][$interfaceLanguage] ?? $interfaceLanguage;
        return in_array($interfaceLanguage, ['de', 'en', 'fr', 'ru', 'ar', 'uk', 'zh'], true)
            ? self::VOICE_LANGUAGE_MAP[$interfaceLanguage] : '';
    }

    public function normalizeVoiceLanguage(string $language): string {
        $normalized = trim($language);
        return in_array($normalized, self::ALLOWED_VOICE_LANGUAGES, true) ? $normalized : '';
    }
}
