<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\Tutor\QuestionSanitizer;
use PHPUnit\Framework\TestCase;

class QuestionSanitizerTest extends TestCase {
    public function testRemovesEverySolutionFieldAtEveryDepthWithoutChangingQuestionOrOptionOrder(): void {
        $hidden = array_fill_keys(['is_correct', 'explanation', 'hint', 'instructor_note', 'note_visible',
            'reviewer_id', 'exam_key', 'option_feedback', 'background_fact', 'key_takeaway',
            'model_answer', 'correct_answer', 'correct_answer_ids'], 'SECRET');
        $question = ['text' => 'A question', 'answers' => [
            ['id' => 8, 'text' => 'First'] + $hidden,
            ['id' => 3, 'text' => 'Second', 'nested' => $hidden],
        ]] + $hidden;
        $this->assertSame(['text' => 'A question', 'answers' => [
            ['id' => 8, 'text' => 'First'], ['id' => 3, 'text' => 'Second', 'nested' => []],
        ]], (new QuestionSanitizer())->forLearner($question));
        $this->assertSame('SECRET', $question['explanation'], 'the source stays unchanged');
    }

    public function testPbqStripsDecodedAndStoredJsonIncludingNestedEvaluation(): void {
        $pbq = ['panels' => [['label' => 'CLI', 'evaluation' => ['required_pattern' => 'SECRET'],
            'expected_value' => 'SECRET', 'nested' => ['correct' => 'SECRET', 'hint' => 'SECRET']]]];
        foreach ([$pbq, json_encode($pbq)] as $value) {
            $this->assertSame(['pbq_config' => ['panels' => [['label' => 'CLI', 'nested' => []]]]],
                (new QuestionSanitizer())->forLearner(['pbq_config' => $value]));
        }
        $this->assertSame(['pbq_config' => null], (new QuestionSanitizer())->forLearner(['pbq_config' => '{broken']));
    }
}
