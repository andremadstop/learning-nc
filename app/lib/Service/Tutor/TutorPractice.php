<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Db\TutorEvent;

/**
 * Practice = a card that must not schedule another review, promote a box or award XP: it was rated
 * earlier in this session, or it was served although it was not due (walk mode fills up with seen cards).
 */
final class TutorPractice {
    /** @param list<TutorEvent> $history events before the attempt being judged */
    public static function isPractice(array $history, int $questionId): bool {
        foreach ($history as $e) {
            if ($e->getQuestionId() === $questionId
                && in_array($e->getType(), ['answer_checked', 'self_assessed', 'practice_only'], true)) {
                return true;
            }
        }
        return !self::issuedFlag($history, $questionId, 'due', true);
    }

    /** Flag of the latest card_issued event of a question; $default for events written before the flag existed. */
    public static function issuedFlag(array $history, int $questionId, string $flag, bool $default): bool {
        $value = $default;
        foreach ($history as $e) {
            if ($e->getType() === 'card_issued' && $e->getQuestionId() === $questionId) {
                $payload = json_decode($e->getPayloadJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                $value = (bool)($payload[$flag] ?? $default);
            }
        }
        return $value;
    }
}
