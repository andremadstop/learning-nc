<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Migration;

use PHPUnit\Framework\TestCase;

/**
 * The notice migration keeps the schema rules both engines need: index names of at most 22
 * characters (the notice spec's limit, well inside NC's) and unique across all migrations
 * (PostgreSQL index names are schema-wide), and no NOT NULL boolean (NC refuses it).
 */
class NoticeMigrationShapeTest extends TestCase {
    private const FILE = __DIR__ . '/../../../lib/Migration/Version012200Date20261215090000.php';

    /** @return list<string> index names created in a migration file */
    private static function indexNames(string $file): array {
        preg_match_all("/add(?:Unique)?Index\\(\\s*\\[[^\\]]*\\]\\s*,\\s*'([^']+)'/", (string)file_get_contents($file), $m);
        return $m[1];
    }

    public function testIndexNamesAreShortAndUnique(): void {
        $own = self::indexNames(self::FILE);
        $this->assertCount(13, $own, 'course type + the six notice tables');
        foreach ($own as $name) {
            $this->assertLessThanOrEqual(22, strlen($name), $name);
            $this->assertStringStartsWith('learn_', $name);
        }
        $this->assertSame($own, array_values(array_unique($own)));

        $others = [];
        foreach (glob(__DIR__ . '/../../../lib/Migration/Version*.php') ?: [] as $file) {
            if (realpath($file) !== realpath(self::FILE)) {
                $others = array_merge($others, self::indexNames($file));
            }
        }
        $this->assertSame([], array_values(array_intersect($own, $others)), 'an index name of the notice migration is already used');
    }

    public function testNoNotNullBoolean(): void {
        preg_match_all("/Types::BOOLEAN\\s*,\\s*\\[([^\\]]*)\\]/", (string)file_get_contents(self::FILE), $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $options) {
            $this->assertStringContainsString("'notnull' => false", $options);
        }
    }

    public function testEveryTableIsGuarded(): void {
        $code = (string)file_get_contents(self::FILE);
        foreach (['learning_notices', 'learning_notice_versions', 'learning_notice_groups', 'learning_notice_assign', 'learning_notice_dues', 'learning_notice_reminders'] as $table) {
            $this->assertStringContainsString("hasTable('" . $table . "')", $code, $table);
            $this->assertStringContainsString("createTable('" . $table . "')", $code, $table);
        }
        $this->assertStringContainsString("hasColumn('course_type')", $code);
    }

    public function testTheSecondNoticeStepOnlyAddsGuardedNullableColumns(): void {
        $code = (string)file_get_contents(__DIR__ . '/../../../lib/Migration/Version012300Date20261215120000.php');
        foreach (['unlink_requested_at', 'notice_seen_version'] as $column) {
            $this->assertStringContainsString("hasColumn('" . $column . "')", $code, $column);
        }
        preg_match_all("/addColumn\\('([a-z_]+)',\\s*Types::[A-Z]+,\\s*\\[([^\\]]*)\\]/", $code, $m);
        $this->assertSame(['unlink_requested_at', 'notice_seen_version'], $m[1]);
        foreach ($m[2] as $options) {
            $this->assertStringContainsString("'notnull' => false", $options);
        }
        $this->assertStringNotContainsString('postSchemaChange', $code, 'a fresh install runs changeSchema() only');
    }

    /** Version binding: one nullable INTEGER on the opens and the confirmations, nothing else. */
    public function testTheVersionBindingStepOnlyAddsTheNullableVersionNumber(): void {
        $code = (string)file_get_contents(__DIR__ . '/../../../lib/Migration/Version012400Date20261215160000.php');
        $this->assertStringContainsString("'learning_doc_opens', 'learning_doc_confirms'", $code);
        $this->assertStringContainsString("hasColumn('notice_version_no')", $code);
        preg_match_all("/addColumn\\('([a-z_]+)',\\s*Types::([A-Z]+),\\s*\\[([^\\]]*)\\]/", $code, $m);
        $this->assertSame(['notice_version_no'], $m[1]);
        $this->assertSame(['INTEGER'], $m[2]);
        $this->assertStringContainsString("'notnull' => false", $m[3][0]);
        $this->assertStringNotContainsString('postSchemaChange', $code, 'a fresh install runs changeSchema() only');
        $this->assertStringNotContainsString('OCA\\Learning', preg_replace('/^namespace .*$/m', '', $code) ?? '', 'no app class');
    }

    /** Earlier periods: made in changeSchema(), no unique index (a rejoin in the same second must not fail). */
    public function testTheEarlierPeriodsTableIsGuardedAndItsIndexesAreNew(): void {
        $file = realpath(__DIR__ . '/../../../lib/Migration/Version012500Date20261224090000.php');
        $this->assertIsString($file);
        $code = (string)file_get_contents($file);
        $this->assertStringContainsString("hasTable('learning_notice_periods')", $code);
        $this->assertStringNotContainsString('addUniqueIndex', $code);
        $own = self::indexNames($file);
        $this->assertSame(['learn_ntcp_crs_usr_idx', 'learn_ntcp_user_idx'], $own);
        foreach (glob(__DIR__ . '/../../../lib/Migration/Version*.php') ?: [] as $other) {
            if (realpath($other) !== $file) {
                $this->assertSame([], array_values(array_intersect($own, self::indexNames($other))), basename($other));
            }
        }
    }
}
