<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\Tutor\TutorToolCatalog;
use PHPUnit\Framework\TestCase;

final class TutorToolCatalogTest extends TestCase {
    public function testExactSnapshotAndNoGradingTools(): void {
        $tools = TutorToolCatalog::all();
        self::assertSame(trim(file_get_contents(__DIR__ . '/../../../Fixtures/tutor/tools.json')),
            json_encode($tools, JSON_THROW_ON_ERROR));
        self::assertSame(['get_learner_state', 'next_card', 'check_answer', 'give_hint', 'search_material', 'log_misconception', 'end_session'], array_column($tools, 'name'));
        self::assertNotContains('self_assess', array_column($tools, 'name'));
        foreach ($tools as $tool) {
            self::assertFalse($tool['parameters']['additionalProperties']);
            foreach (['courseId', 'poolId', 'questionId', 'itemId', 'rating', 'correct'] as $forbidden) {
                self::assertArrayNotHasKey($forbidden, (array)$tool['parameters']['properties']);
            }
        }
    }
}
