<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

/**
 * Draws the report of a notice as a PDF from a layout model (NoticeReportPdf::model()): every
 * text is already translated and formatted, the renderer only places it.
 *
 * The library is optional at runtime: an installation without it answers isAvailable() = false,
 * the route answers 503 pdf_unavailable and the report hides the button.
 */
interface NoticePdfRenderer {
    public function isAvailable(): bool;

    /**
     * The PDF bytes.
     *
     * @param array{
     *     title: string,
     *     rtl: bool,
     *     meta: list<array{0: string, 1: string}>,
     *     sections: list<array{heading: string, lines: list<string>, bar: list<array{status: string, count: int}>, columns: list<array{label: string, width: float}>, rows: list<list<string>>, empty: string}>,
     *     footer: string,
     *     page_label: string,
     *     created_at: int,
     * } $document
     * @throws \RuntimeException when the library is missing or fails
     */
    public function render(array $document): string;
}
