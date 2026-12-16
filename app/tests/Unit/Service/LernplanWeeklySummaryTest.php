<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\LernplanService;
use PHPUnit\Framework\TestCase;

/**
 * The weekly table of the progress note rebuilds the correct answers from each day's accuracy.
 * While a graded exam runs, the sessions on its pools are left out of that accuracy, so it is
 * taken over the scored questions, not over every question answered that day.
 */
class LernplanWeeklySummaryTest extends TestCase {
    /** @param list<array<string, mixed>> $history */
    private function weeks(array $history): array {
        $service = (new \ReflectionClass(LernplanService::class))->newInstanceWithoutConstructor();
        return (new \ReflectionMethod(LernplanService::class, 'buildWeeklySummary'))->invoke($service, $history);
    }

    public function testTheAccuracyIsTakenOverTheScoredQuestions(): void {
        $weeks = $this->weeks([[
            'date' => date('Y-m-d'), 'sessions_count' => 2, 'questions_answered' => 4,
            'scored_questions' => 2, 'accuracy' => 50.0,
        ]]);

        $thisWeek = end($weeks);
        $this->assertSame(4, $thisWeek['questions']);
        $this->assertSame(50.0, $thisWeek['accuracy']);
    }

    public function testADayWithoutScoredQuestionsDoesNotPullTheWeekDown(): void {
        $weeks = $this->weeks([
            ['date' => date('Y-m-d'), 'sessions_count' => 1, 'questions_answered' => 10, 'scored_questions' => 10, 'accuracy' => 80.0],
            ['date' => date('Y-m-d'), 'sessions_count' => 1, 'questions_answered' => 10, 'scored_questions' => 0, 'accuracy' => 0.0],
        ]);

        $this->assertSame(80.0, end($weeks)['accuracy']);
    }
}
