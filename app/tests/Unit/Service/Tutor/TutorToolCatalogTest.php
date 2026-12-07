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
        self::assertSame(['get_learner_state', 'next_card', 'check_answer', 'give_hint', 'search_material', 'log_misconception', 'end_session',
            'suggest_material', 'show_material', 'navigate'], array_column($tools, 'name'));
        self::assertNotContains('self_assess', array_column($tools, 'name'));
        foreach ($tools as $tool) {
            self::assertFalse($tool['parameters']['additionalProperties']);
            foreach (['courseId', 'poolId', 'questionId', 'itemId', 'fileId', 'documentId', 'path', 'url', 'rating', 'correct'] as $forbidden) {
                self::assertArrayNotHasKey($forbidden, (array)$tool['parameters']['properties']);
            }
        }
    }

    public function testNavigateEnumIsExactAndMaterialToolsTakeNoIds(): void {
        $tools = array_column(TutorToolCatalog::all(), null, 'name');
        self::assertCount(10, $tools);
        self::assertSame(['tutor', 'skill_map', 'course_materials', 'course_training', 'course_leitner', 'course_progress'],
            $tools['navigate']['parameters']['properties']['view']['enum']);
        self::assertSame(['view'], $tools['navigate']['parameters']['required']);
        self::assertSame(['ref'], array_keys($tools['show_material']['parameters']['properties']));
        self::assertSame(64, $tools['show_material']['parameters']['properties']['ref']['maxLength']);
        self::assertSame([], (array)$tools['suggest_material']['parameters']['properties']);
        foreach (['suggest_material', 'show_material', 'navigate'] as $name) {
            self::assertStringNotContainsString('/', $tools[$name]['description']);
            self::assertMatchesRegularExpression('/^[\x20-\x7e]+$/', $tools[$name]['description']);
        }
    }
}
