<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Vendor\Com\Tecnick\Pdf\Tcpdf;

/**
 * Places a layout model (NoticeReportPdf::model()) on A4 landscape pages with tc-lib-pdf; used by
 * TcLibNoticeRenderer only, after it loaded the library. One instance draws one document.
 *
 * Tables repeat their header on every page; a row never splits across pages. The footer
 * (page x of y, the hash line) is added to every page at the end, when the page count is known.
 */
final class NoticePdfLayout {
    private const PAGE_W = 297.0;
    private const MARGIN = 10.0;
    private const BODY_BOTTOM = 194.0;
    private const FOOTER_Y = 198.0;
    private const SIZE_TITLE = 14.0;
    private const SIZE_HEADING = 10.5;
    private const SIZE_TEXT = 8.5;
    private const SIZE_TABLE = 7.5;
    private const SIZE_FOOTER = 6.5;
    private const CELL_PAD = 0.7;
    private const BAR_COLORS = [
        'on_time' => '#2e7d32',
        'late' => '#f9a825',
        'open' => '#90a4ae',
        'overdue' => '#c62828',
        'disabled' => '#cfd8dc',
        'left' => '#bcaaa4',
    ];

    private float $y = self::MARGIN;
    private int $baseFont;
    private ?float $size = null;
    /** @var list<int> */
    private array $pages = [];

    public function __construct(
        private Tcpdf $pdf,
        private string $fontFile,
        private bool $rtl,
    ) {
    }

    /**
     * @param array{
     *     title: string,
     *     meta: list<array{0: string, 1: string}>,
     *     sections: list<array{heading: string, lines: list<string>, bar: list<array{status: string, count: int}>, columns: list<array{label: string, width: float}>, rows: list<list<string>>, empty: string}>,
     *     footer: string,
     *     page_label: string,
     * } $document
     */
    public function draw(array $document): string {
        $this->pdf->setRTL($this->rtl);
        $this->pdf->setDefaultCellPadding(0, 0, 0, 0);
        $this->pdf->setDefaultCellMargin(0, 0, 0, 0);
        $font = $this->pdf->font->insert($this->pdf->pon, TcLibNoticeRenderer::FONT, '', self::SIZE_TEXT, null, null, $this->fontFile);
        $this->baseFont = (int)$font['idx'];
        $this->size = self::SIZE_TEXT;
        $this->newPage();

        $this->paragraph($document['title'], self::SIZE_TITLE, 2.0);
        foreach ($document['meta'] as [$label, $value]) {
            $this->paragraph($label . ': ' . $value, self::SIZE_TEXT, 0.4);
        }
        $this->y += 3.0;

        foreach ($document['sections'] as $section) {
            $this->section($section);
        }

        $total = count($this->pages);
        foreach ($this->pages as $index => $pid) {
            $this->footer($pid, $document['footer'], str_replace(['{page}', '{pages}'], [(string)($index + 1), (string)$total], $document['page_label']));
        }
        return $this->pdf->getOutPDFString();
    }

    /**
     * @param array{heading: string, lines: list<string>, bar: list<array{status: string, count: int}>, columns: list<array{label: string, width: float}>, rows: list<list<string>>, empty: string} $section
     */
    private function section(array $section): void {
        $this->ensureSpace(30.0);
        $this->paragraph($section['heading'], self::SIZE_HEADING, 1.0);
        foreach ($section['lines'] as $line) {
            $this->paragraph($line, self::SIZE_TEXT, 0.4);
        }
        $this->bar($section['bar']);
        if ($section['rows'] === []) {
            $this->paragraph($section['empty'], self::SIZE_TEXT, 4.0);
            return;
        }
        $widths = $this->columnWidths($section['columns']);
        $labels = array_map(static fn (array $c): string => $c['label'], $section['columns']);
        $this->tableRow($labels, $widths, true);
        foreach ($section['rows'] as $row) {
            if (!$this->tableRow($row, $widths, false)) {
                $this->newPage();
                $this->tableRow($labels, $widths, true);
                $this->tableRow($row, $widths, false, true);
            }
        }
        $this->y += 5.0;
    }

    /**
     * Draws one table row at the current position. A row that does not fit on the page is not
     * drawn (false), unless $force: then it is drawn anyway (a row taller than a page).
     *
     * @param list<string> $cells
     * @param list<float> $widths
     */
    private function tableRow(array $cells, array $widths, bool $header, bool $force = false): bool {
        $this->useSize(self::SIZE_TABLE);
        $outs = [];
        $height = 0.0;
        $x = 0.0;
        foreach ($widths as $i => $width) {
            $text = (string)($cells[$i] ?? '');
            if ($text !== '') {
                $outs[] = $this->pdf->getTextCell(
                    $text,
                    $this->x($x, $width) + self::CELL_PAD,
                    $this->y + self::CELL_PAD,
                    $width - 2 * self::CELL_PAD,
                    0,
                    0,
                    0,
                    'T',
                    $this->rtl ? 'R' : 'L',
                    null,
                    [],
                    0,
                    0,
                    0,
                    0,
                    true,
                    true,
                    false,
                    false,
                    false,
                    false,
                    false,
                    false,
                );
                $height = max($height, (float)$this->pdf->getLastCellBBox()['h']);
            }
            $x += $width;
        }
        $height = max($height, 3.0) + 2 * self::CELL_PAD;
        if (!$force && $this->y + $height > self::BODY_BOTTOM) {
            return false;
        }
        $total = array_sum($widths);
        if ($header) {
            // @phpstan-ignore argument.type (the prefixed library's type alias StyleDataOpt does not resolve; the array has its shape)
            $this->shape($this->pdf->graph->getRect(self::MARGIN, $this->y, $total, $height, 'F', ['all' => ['fillColor' => '#eceff1']]));
        }
        foreach ($outs as $out) {
            $this->pdf->page->addContent($out);
        }
        $this->y += $height;
        $this->shape($this->pdf->graph->getLine(self::MARGIN, $this->y, self::MARGIN + $total, $this->y, ['lineWidth' => 0.1, 'lineColor' => '#b0bec5']));
        return true;
    }

    /**
     * The summary bar of a document: one part per state, as wide as its share.
     *
     * @param list<array{status: string, count: int}> $parts
     */
    private function bar(array $parts): void {
        $sum = array_sum(array_map(static fn (array $p): int => max(0, $p['count']), $parts));
        if ($sum === 0) {
            return;
        }
        $width = 120.0;
        $x = 0.0;
        foreach ($parts as $part) {
            if ($part['count'] <= 0) {
                continue;
            }
            $w = $width * $part['count'] / $sum;
            $color = self::BAR_COLORS[$part['status']] ?? '#cfd8dc';
            // @phpstan-ignore argument.type (the prefixed library's type alias StyleDataOpt does not resolve; the array has its shape)
            $this->shape($this->pdf->graph->getRect($this->x($x, $w), $this->y + 0.5, $w, 3.0, 'F', ['all' => ['fillColor' => $color]]));
            $x += $w;
        }
        $this->y += 5.5;
    }

    private function paragraph(string $text, float $size, float $after): void {
        if ($text === '') {
            return;
        }
        $this->useSize($size);
        $width = self::PAGE_W - 2 * self::MARGIN;
        $out = $this->pdf->getTextCell($text, self::MARGIN, $this->y, $width, 0, 0, 0, 'T', $this->rtl ? 'R' : 'L', null, [], 0, 0, 0, 0, true, true, false, false, false, false, false, false);
        $height = (float)$this->pdf->getLastCellBBox()['h'];
        if ($this->y + $height > self::BODY_BOTTOM) {
            $this->newPage();
            $out = $this->pdf->getTextCell($text, self::MARGIN, $this->y, $width, 0, 0, 0, 'T', $this->rtl ? 'R' : 'L', null, [], 0, 0, 0, 0, true, true, false, false, false, false, false, false);
            $height = (float)$this->pdf->getLastCellBBox()['h'];
        }
        $this->pdf->page->addContent($out);
        $this->y += $height + $after;
    }

    private function footer(int $pid, string $text, string $pageLabel): void {
        $this->pdf->setCurrentPage($pid);
        $this->useSize(self::SIZE_FOOTER, $pid);
        $width = self::PAGE_W - 2 * self::MARGIN;
        $this->shape($this->pdf->graph->getLine(self::MARGIN, self::FOOTER_Y - 1.0, self::PAGE_W - self::MARGIN, self::FOOTER_Y - 1.0, ['lineWidth' => 0.1, 'lineColor' => '#b0bec5']), $pid);
        $this->pdf->page->addContent($this->pdf->getTextCell($text, self::MARGIN, self::FOOTER_Y, $width - 30.0, 0, 0, 0, 'T', $this->rtl ? 'R' : 'L', null, [], 0, 0, 0, 0, true, true, false, false, false, false, false, false), $pid);
        $this->pdf->page->addContent($this->pdf->getTextCell($pageLabel, $this->x($width - 28.0, 28.0), self::FOOTER_Y, 28.0, 0, 0, 0, 'T', $this->rtl ? 'L' : 'R', null, [], 0, 0, 0, 0, true, true, false, false, false, false, false, false), $pid);
    }

    /** A shape in its own graphics state, so its colours and line width never reach the text. */
    private function shape(string $content, int $pid = -1): void {
        $this->pdf->page->addContent("q\n" . $content . "Q\n", $pid);
    }

    private function ensureSpace(float $needed): void {
        if ($this->y + $needed > self::BODY_BOTTOM) {
            $this->newPage();
        }
    }

    private function newPage(): void {
        $page = $this->pdf->addPage(['format' => 'A4', 'orientation' => 'L']);
        $this->pages[] = (int)$page['pid'];
        $this->y = self::MARGIN;
        // the font of the new page: the library carries it over, this makes sure
        $this->pdf->page->addContent($this->pdf->font->getOutCurrentFont());
    }

    /** Makes the font of this size current, on the current page or on $pid. */
    private function useSize(float $size, int $pid = -1): void {
        if ($this->size === $size && $pid === -1) {
            return;
        }
        if ($this->pdf->font->getStackSize() > 1) {
            $this->pdf->font->popLastFont();
        }
        $font = $this->pdf->font->cloneFont($this->pdf->pon, $this->baseFont, null, $size);
        $this->pdf->page->addContent($font['out'], $pid);
        $this->size = $size;
    }

    /**
     * The left edge of a column that starts $offset mm into the table: from the left margin, or
     * from the right margin for a right-to-left document.
     */
    private function x(float $offset, float $width): float {
        return $this->rtl ? self::PAGE_W - self::MARGIN - $offset - $width : self::MARGIN + $offset;
    }

    /**
     * The column widths in mm: the relative widths of the model spread over the page width.
     *
     * @param list<array{label: string, width: float}> $columns
     * @return list<float>
     */
    private function columnWidths(array $columns): array {
        $sum = array_sum(array_map(static fn (array $c): float => max(0.1, $c['width']), $columns));
        $page = self::PAGE_W - 2 * self::MARGIN;
        return array_map(static fn (array $c): float => $page * max(0.1, $c['width']) / $sum, $columns);
    }
}
