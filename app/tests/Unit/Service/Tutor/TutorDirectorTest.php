<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\Tutor\TutorDirector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TutorDirectorTest extends TestCase {
    public static function moves(): iterable {
        yield ['idle', null, false, false, 'propose_next'];
        yield ['recall', null, false, false, 'ask_recall'];
        yield ['recall', null, false, true, 'socratic_probe'];
        yield ['recall', null, true, false, 'deliver_hint'];
        yield ['awaiting_answer', null, true, false, 'deliver_hint'];
        yield ['awaiting_answer', null, false, false, 'socratic_probe'];
        yield ['open_input', null, false, false, 'ask_recall'];
        yield ['needs_review', null, true, false, 'compare_with_model_answer'];
        yield ['checked', ['correct' => false], true, true, 'explain_after_wrong'];
        yield ['checked', ['correct' => true, 'confidence' => 'unsure'], false, false, 'elaborate'];
        yield ['checked', ['correct' => true, 'confidence' => 'sure', 'sure_correct' => 1], false, false, 'reinforce'];
        yield ['checked', ['correct' => true, 'confidence' => 'sure', 'sure_correct' => 3], false, false, 'elaborate'];
        yield ['checked', ['correct' => true, 'confidence' => 'sure', 'sure_correct' => 6], false, false, 'elaborate'];
        yield ['checked', ['correct' => true, 'confidence' => 'sure', 'sure_correct' => 4], false, true, 'elaborate'];
        yield ['summary', null, true, true, 'summarize'];
    }

    #[DataProvider('moves')]
    public function testMove(string $phase, ?array $last, bool $hint, bool $question, string $expected): void {
        $this->assertSame($expected, (new TutorDirector())->move($phase, $last, $hint, $question));
    }
}
