<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Service\GeminiService;

/**
 * What a tutor preference may say (S20). Fixed value lists for the four enum keys; goal_hint is the
 * only free text and passes a filter that rejects health, personality, emotion and Art. 9 terms.
 * False positives are acceptable: a rejected hint costs one retry, an accepted one a profile that
 * says something about the person.
 *
 * `language` is a register (plain words or technical terms), never a language code: the answer
 * language stays with GeminiService::resolveResponseLanguage and content_language.
 */
final class LearnerPreferencePolicy {
    public const VALUES = [
        'explain_style' => ['analogy', 'example', 'steps'],
        'pace' => ['slow', 'normal', 'fast'],
        'brevity' => ['short', 'normal', 'detailed'],
        'language' => ['plain', 'technical'],
        'goal_hint' => null,
    ];

    public const GOAL_HINT_MAX = 120;
    public const EVIDENCE_MAX = 200;

    /**
     * de/en stems first, then fr, ru, uk, ar, zh_CN (the app's interface languages). Stems that collide with
     * the app's own subject matter are anchored at the word start or carry an exclusion: fault tolerance,
     * Threat Intelligence, disable SELinux, kernel panic, incremental backup, health check, stress test,
     * Moodle.
     */
    private const SENSITIVE_PATTERN = '/(adhd|adhs|autis|asperger|dyslex|legasthen|dyskalk|depress|anxi|angst|(?<!kernel )\bpanic\b|panik|burnout|trauma|therap|medikament|medicat|\bdiagnos(?!e\b|ing\b|tic)|krank|illness|\bdisab(?!le)|behinder|handicap|\bhealth(?!\s+check)|gesundheit|schwanger|pregnan|\bmental|psych|introvert|extrovert|narzis|personality|persönlichkeit|\bcharakter(?!istik)|temperament|emotion|gefühl|feeling|\bmood(?!le)|stimmung|frustr|wütend|angry|traurig|sad\b|nervös|nervous|\bstress(?!\s+test)|überfordert|overwhelm|ängstlich|\bupset|\bworri|\bbored|\btired|\bexhausted|\bscared|\bafraid|\bfear(?:s|ed|ful)?\b(?!,?\s+uncertainty)|besorgt|\bsorgen\s+mach|mach\w*\s+(?:mir\s+|dir\s+|sich\s+|uns\s+)?sorgen|ich\s+sorge\s+mich|\bmüde|erschöpft|gelangweilt|\bfaul(?!t)|lazy|\bdumm(?!y)|stupid|\bintelligen(?!ce\b)|\biq\b|religi|politi|sexu|ethni|herkunft'
        . '|inquiet|(?<!alert )(?<!alarm )fatigu|ennuyé|\bpeur\b|déprim|angoiss|santé|médic|thérap|timide|paresseu|colère|triste|nerveu|surmené|handicapé'
        . '|устал|боюсь|скучн|беспоко|тревог|депресс|стресс|паник|аутизм|дислекс|здоровь|болезн|раздраж|злост|груст|нервн|ленив|глуп|тупой|психо|психи|диагноз|личност|инвалид|политик|сдвг'
        . '|втомл|нудн|хвилюєт|хвилюв|хвилюю|тривог|депрес|стрес|хвор|гнів|сумн|нервов|лінив|дурн|психі|діагноз|особистіс|інвалід|релігі|політик'
        . '|قلق|اكتئاب|توتر|توحد|عسر القراءة|مرض|الصحة|غضب|حزين|كسول|غبي|نفسي|تشخيص|شخصية|إعاقة|ديني|سياس'
        . '|疲惫|害怕|担心|无聊|恐惧|焦虑|抑郁|压力|恐慌|自闭|阅读障碍|健康|疾病|生病|愤怒|沮丧|悲伤|紧张|懒|笨|心理|诊断|性格|人格|残疾|宗教|政治|多动)/iu';

    private const LINK_PATTERN = '~(https?://|ftp://|www\.|[\w.+-]+@[\w-]+\.[\w.-]+|\b[\p{L}\d-]+\.(com|de|org|net|io|info|ru|uk|fr|cn|me|ly)\b)~iu';

    /** @return string|null the canonical value, null when the key or value is not allowed */
    public static function normalize(string $key, string $value): ?string {
        if (!array_key_exists($key, self::VALUES)) {
            return null;
        }
        $value = self::tidy($value);
        if ($value === null || $value === '') {
            return null;
        }
        $allowed = self::VALUES[$key];
        if ($allowed !== null) {
            $lower = mb_strtolower($value);
            return in_array($lower, $allowed, true) ? $lower : null;
        }
        return self::freeTextOk($value, self::GOAL_HINT_MAX) ? $value : null;
    }

    /** Evidence is where "seems frustrated" would show up: same filter as goal_hint. */
    public static function evidenceAllowed(string $text): bool {
        $text = self::tidy($text);
        return $text !== null && $text !== '' && self::freeTextOk($text, self::EVIDENCE_MAX);
    }

    /** Evidence text as stored: normalized and capped. Call only after evidenceAllowed(). */
    public static function evidenceText(string $text): string {
        return mb_substr(self::tidy($text) ?? '', 0, self::EVIDENCE_MAX);
    }

    public static function hash(string $canonical): string {
        return sha1(mb_strtolower($canonical));
    }

    /** NFKC, trimmed, whitespace collapsed; null when the text is not valid UTF-8. */
    private static function tidy(string $text): ?string {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }
        $text = trim($text);
        if (preg_match('/[\p{Cc}\p{Cf}]/u', $text) === 1) {
            return null;
        }
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private static function freeTextOk(string $text, int $max): bool {
        return mb_strlen($text) <= $max
            && !str_contains($text, '<') && !str_contains($text, '>')
            && !GeminiService::containsInjectionPattern($text)
            && preg_match(self::LINK_PATTERN, $text) !== 1
            && preg_match(self::SENSITIVE_PATTERN, $text) !== 1
            && !self::hasMixedScriptWord($text);
    }

    /**
     * A word that mixes Latin with Cyrillic or Greek letters is a homoglyph attempt ("frustrаted" with a
     * Cyrillic а): NFKC does not fold those, so the stem filter would not see them.
     */
    private static function hasMixedScriptWord(string $text): bool {
        foreach (preg_split('/[^\p{L}\p{M}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (preg_match('/\p{Latin}/u', $word) === 1 && preg_match('/[\p{Cyrillic}\p{Greek}]/u', $word) === 1) {
                return true;
            }
        }
        return false;
    }
}
