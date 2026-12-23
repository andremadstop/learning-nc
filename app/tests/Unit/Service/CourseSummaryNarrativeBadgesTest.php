<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\RagChunkMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseSummaryService;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\Llm\ConnectionStore;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCA\Learning\Service\Llm\LlmSession;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Audit #71: the narrative prompt read the badges through a key getUserBadges() never returns
 * ('badge_key'), so it always said 'VERDIENTE BADGES: Keine' — and the list held unearned badges.
 */
#[AllowMockObjectsWithoutExpectations]
class CourseSummaryNarrativeBadgesTest extends TestCase {
    public function testTheNarrativePromptNamesOnlyTheEarnedBadges(): void {
        $prompt = $this->promptFor([
            'badges' => [
                ['badge_id' => 'first_steps', 'name' => 'Erste Schritte', 'earned' => true],
                ['badge_id' => 'streak_7', 'name' => 'Wochenserie', 'earned' => true],
                ['badge_id' => 'marathon', 'name' => 'Marathon', 'earned' => false],
            ],
        ]);
        $this->assertStringContainsString('VERDIENTE BADGES: Erste Schritte, Wochenserie', $prompt);
        $this->assertStringNotContainsString('Marathon', $prompt);
    }

    /** The prompt read a key 'topic' the trouble spots never had, so it always said 'Keine'. */
    public function testTheNarrativePromptKnowsTheTroubleSpots(): void {
        $prompt = $this->promptFor(['trouble_spots' => [
            ['question_id' => 4711, 'attempts' => 5, 'accuracy' => 20.0],
            ['question_id' => 4712, 'attempts' => 3, 'accuracy' => 33.3],
        ]]);
        $this->assertStringContainsString('SCHWACHSTELLEN: 2 Fragen', $prompt);
        $this->assertStringContainsString('20% bei 5 Versuchen, 33.3% bei 3 Versuchen', $prompt);
        $this->assertStringNotContainsString('4711', $prompt);
        $this->assertStringContainsString('SCHWACHSTELLEN: Keine', $this->promptFor(['trouble_spots' => []]));
    }

    /** @param array<string, mixed> $summary */
    private function promptFor(array $summary): string {
        $gemini = $this->createMock(GeminiService::class);
        $gemini->method('begin')->willReturn(new LlmSession(ConnectionStore::legacyGemini(true), 'alice', LlmPurpose::CourseNarrative, 0));
        $prompt = null;
        $gemini->method('generateNote')->willReturnCallback(function (string $sys, string $user) use (&$prompt): string {
            $prompt = $user;
            return 'Narrative';
        });

        $service = $this->getMockBuilder(CourseSummaryService::class)
            ->setConstructorArgs([
                new FakeDbConnection([]),
                $this->createMock(CourseMemberMapper::class),
                $this->createMock(BadgeService::class),
                $this->createMock(StreakService::class),
                $this->createMock(RagChunkMapper::class),
                $gemini,
            ])
            ->onlyMethods(['getSnapshot', 'getStudentSummary'])
            ->getMock();
        $service->method('getSnapshot')->willReturn(null);
        $service->method('getStudentSummary')->willReturn($summary);

        $this->assertSame('Narrative', $service->generateAndCacheNarrative(7, 'alice'));
        $this->assertIsString($prompt);
        return $prompt;
    }
}
