<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Service\PbqSolutionStripper;

class QuestionSanitizer {
    private const HIDDEN = [
        'is_correct', 'explanation', 'hint', 'instructor_note', 'note_visible',
        'reviewer_id', 'exam_key', 'option_feedback', 'background_fact',
        'key_takeaway', 'model_answer',
    ];

    public function forLearner(array $q): array {
        $safe = [];
        foreach ($q as $key => $value) {
            if (is_string($key) && (in_array($key, self::HIDDEN, true) || str_starts_with($key, 'correct_answer'))) {
                continue;
            }
            if ($key === 'pbq_config') {
                // Some callers still carry the stored JSON instead of its decoded form.
                if (is_string($value)) {
                    $value = json_decode($value, true);
                }
                $value = PbqSolutionStripper::strip($value);
            }
            $safe[$key] = is_array($value) ? $this->forLearner($value) : $value;
        }
        return $safe;
    }
}
