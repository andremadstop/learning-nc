<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

class TutorDirector {
    /**
     * lastCheck is server state, never learner/model input. sure_correct is the session's
     * cumulative count (after the check); confidence is 'sure' or 'unsure'.
     */
    public function move(string $phase, ?array $lastCheck, bool $hintRequested, bool $isQuestion): string {
        if ($phase === 'summary') {
            return 'summarize';
        }
        if ($phase === 'needs_review') {
            return 'compare_with_model_answer';
        }
        if (in_array($phase, ['recall', 'awaiting_answer'], true) && $hintRequested) {
            return 'deliver_hint';
        }
        if ($phase === 'recall' || $phase === 'open_input') {
            return $isQuestion ? 'socratic_probe' : 'ask_recall';
        }
        if ($phase === 'awaiting_answer') {
            return 'socratic_probe';
        }
        if ($phase === 'checked' && $lastCheck !== null) {
            if (!($lastCheck['correct'] ?? false)) {
                return 'explain_after_wrong';
            }
            $sureCorrect = (int)($lastCheck['sure_correct'] ?? 0);
            if ($isQuestion || ($lastCheck['confidence'] ?? null) === 'unsure'
                || ($sureCorrect > 0 && $sureCorrect % 3 === 0)) {
                return 'elaborate';
            }
            return 'reinforce';
        }
        return 'propose_next';
    }
}
