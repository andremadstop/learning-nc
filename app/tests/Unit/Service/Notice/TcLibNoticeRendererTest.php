<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Service\CsvExportL10n;
use OCA\Learning\Service\Notice\NoticeReportCsv;
use OCA\Learning\Service\Notice\TcLibNoticeRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The real PDF library (vendor-scoped/, built by scripts/build-vendor.sh; the gate container
 * builds it) and the real font (fonts/), read back with poppler (pdftotext, pdfinfo, pdffonts):
 *  - the output is a PDF with its font embedded as a subset;
 *  - 200 people spread over several pages, every one exactly once, the table header and the
 *    footer on every page, "page x of y" right;
 *  - every page's footer carries the sha256 of the CSV body (NoticeReportCsv::body());
 *  - names in Cyrillic, Arabic and Chinese come back out of the PDF as text;
 *  - without the library (or its font) it is not available and renders nothing.
 * The library and poppler are required: a missing one fails, it never skips.
 */
#[AllowMockObjectsWithoutExpectations]
class TcLibNoticeRendererTest extends TestCase {
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void {
        $this->assertTrue((new TcLibNoticeRenderer())->isAvailable(), 'app/vendor-scoped or app/fonts is missing: run scripts/build-vendor.sh (the gate container builds it)');
        foreach (['pdftotext', 'pdfinfo', 'pdffonts'] as $tool) {
            $this->assertNotSame('', trim((string)shell_exec('command -v ' . $tool)), $tool . ' (poppler-utils) is required');
        }
    }

    protected function tearDown(): void {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /**
     * A layout model as NoticeReportPdf builds it.
     *
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private static function document(array $names, bool $rtl = false, string $footer = 'CSV (SHA-256): x'): array {
        $columns = [];
        foreach (['Name', 'Via', 'Since', 'Due date', 'Status', 'Confirmed on', 'Version', 'Days late', 'Last reminder', 'Left on', 'Reason'] as $i => $label) {
            $columns[] = ['label' => $label, 'width' => $i === 0 ? 2.2 : 1.1];
        }
        return [
            'title' => 'Notice: Test',
            'rtl' => $rtl,
            'meta' => [['Organisation', 'Example'], ['Timezone', 'Europe/Berlin']],
            'sections' => [[
                'heading' => 'Document A',
                'lines' => ['Version 1 · SHA256 aaaaaaaaaaaa'],
                'bar' => [['status' => 'on_time', 'count' => 2], ['status' => 'overdue', 'count' => 1]],
                'columns' => $columns,
                'rows' => array_map(static fn (string $name): array => [$name, 'direct', '2026-12-01 10:00', '2026-12-11 23:59', 'Open', '', '', '', '', '', ''], $names),
                'empty' => 'Nobody',
            ]],
            'footer' => $footer,
            'page_label' => 'Page {page} of {pages}',
            'created_at' => 1_798_759_800,
        ];
    }

    private function file(string $pdf): string {
        $file = (string)tempnam(sys_get_temp_dir(), 'notice-pdf-');
        $this->files[] = $file;
        file_put_contents($file, $pdf);
        return $file;
    }

    /** @return list<string> the text of every page */
    private function pages(string $file): array {
        $text = (string)shell_exec('pdftotext -enc UTF-8 ' . escapeshellarg($file) . ' - 2>&1');
        $pages = explode("\f", $text);
        if (end($pages) === '' || trim((string)end($pages)) === '') {
            array_pop($pages);
        }
        return array_values($pages);
    }

    private function pageCount(string $file): int {
        preg_match('/^Pages:\s+(\d+)/m', (string)shell_exec('pdfinfo ' . escapeshellarg($file) . ' 2>&1'), $m);
        return (int)($m[1] ?? 0);
    }

    /** NFKC (Arabic presentation forms back to letters) without the direction marks pdftotext adds. */
    private static function plain(string $text): string {
        $text = (string)\Normalizer::normalize($text, \Normalizer::FORM_KC);
        return (string)preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    }

    public function testItIsAPdfWithItsFontEmbeddedAsASubset(): void {
        $pdf = (new TcLibNoticeRenderer())->render(self::document(['Lea Muster']));
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('%%EOF', substr($pdf, -32));
        $fonts = array_slice(explode("\n", trim((string)shell_exec('pdffonts ' . escapeshellarg($this->file($pdf)) . ' 2>&1'))), 2);
        $this->assertNotEmpty($fonts, 'the PDF names its fonts');
        foreach ($fonts as $font) {
            $this->assertMatchesRegularExpression('/^[A-Z]{6}\+LearningReportSans\s.*\byes\s+yes\s+yes\b/', $font, 'embedded, subset, with a Unicode map');
        }
    }

    public function testTwoHundredPeopleSpreadOverPagesEveryOneExactlyOnce(): void {
        $names = array_map(static fn (int $i): string => sprintf('Person %03d', $i), range(1, 200));
        $file = $this->file((new TcLibNoticeRenderer())->render(self::document($names)));

        $count = $this->pageCount($file);
        $this->assertGreaterThanOrEqual(5, $count, '200 lines do not fit on a few pages');
        $this->assertLessThanOrEqual(20, $count, 'a line is not taller than it needs');
        $pages = $this->pages($file);
        $this->assertCount($count, $pages);
        $all = implode("\n", $pages);
        foreach ($names as $name) {
            $this->assertSame(1, substr_count($all, $name), $name . ' is in the PDF exactly once');
        }
        preg_match_all('/Person (\d{3})/', $all, $order);
        $this->assertSame(range(1, 200), array_map('intval', $order[1]), 'in the order of the report');
        foreach ($pages as $i => $page) {
            $this->assertStringContainsString('Page ' . ($i + 1) . ' of ' . $count, $page);
            $this->assertStringContainsString('Due date', $page, 'the table header repeats on page ' . ($i + 1));
        }
    }

    public function testEveryFooterCarriesTheHashOfTheCsvBody(): void {
        $l10n = NoticeReportPdfTest::catalogue('de', $this);
        $report = NoticeReportPdfTest::report();
        $report['rows'] = array_merge(...array_fill(0, 30, $report['rows']));
        $export = NoticeReportPdfTest::service($this, $l10n, new TcLibNoticeRenderer())->export(42, 'owner', $report, null, null, 1_798_759_800);

        $hash = hash('sha256', CsvExportL10n::BOM . (new NoticeReportCsv(new CsvExportL10n($l10n)))->body($report));
        $file = $this->file($export['pdf']);
        $pages = $this->pages($file);
        $this->assertGreaterThan(1, count($pages));
        foreach ($pages as $i => $page) {
            $this->assertStringContainsString('CSV (SHA-256): ' . $hash, $page, 'page ' . ($i + 1));
            $this->assertStringContainsString('Audit-Kette: 17 (abcdef012345)', $page, 'page ' . ($i + 1));
        }
    }

    /** @return array<string, array{list<string>, bool}> */
    public static function scripts(): array {
        return [
            'German' => [['Jürgen Groß', 'Änne Weiß'], false],
            'Russian' => [['Пётр Ильич', 'Наталья Сергеевна'], false],
            'Ukrainian' => [['Олена Їжак', 'Ґанна Єрмак'], false],
            'Arabic, right to left' => [['محمد عبد الله', 'فاطمة الزهراء'], true],
            'Chinese' => [['张伟', '李娜', '王秀英'], false],
        ];
    }

    /** @param list<string> $names */
    #[\PHPUnit\Framework\Attributes\DataProvider('scripts')]
    public function testNamesInEveryScriptComeBackOutAsText(array $names, bool $rtl): void {
        $file = $this->file((new TcLibNoticeRenderer())->render(self::document($names, $rtl)));
        $text = self::plain(implode("\n", $this->pages($file)));
        foreach ($names as $name) {
            $this->assertStringContainsString(self::plain($name), $text, $name . ' is extractable');
        }
    }

    public function testWithoutTheLibraryOrItsFontNothingIsRendered(): void {
        $app = dirname(__DIR__, 4);
        $missing = sys_get_temp_dir() . '/no-such-dir-' . bin2hex(random_bytes(4));
        foreach ([
            'no library' => new TcLibNoticeRenderer($missing, $app . '/fonts'),
            'no font' => new TcLibNoticeRenderer($app . '/vendor-scoped', $missing),
        ] as $name => $renderer) {
            $this->assertFalse($renderer->isAvailable(), $name);
            try {
                $renderer->render(self::document(['Lea Muster']));
                $this->fail($name . ': render() must refuse');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('not installed', $e->getMessage(), $name);
            }
        }
    }
}
