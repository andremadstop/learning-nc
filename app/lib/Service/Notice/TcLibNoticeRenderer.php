<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Vendor\Com\Tecnick\Pdf\Tcpdf;

/**
 * The notice report as PDF with tc-lib-pdf (LGPL-3.0-or-later), shipped prefixed in
 * vendor-scoped/ (scripts/build-vendor.sh) and loaded only here, only when it is there.
 *
 * A4 landscape, one merged font for Latin, Cyrillic, Arabic and Chinese (fonts/, see
 * scripts/build-pdf-fonts.sh; the library has no per-glyph fallback), a subset of it embedded in
 * every file. Right-to-left: the columns run from the right and the library orders and shapes
 * every cell itself (bidi + Arabic shaping).
 *
 * Every text goes through getTextCell(), never through the HTML parser: names and titles are
 * typed by people. The library may read the font directory and nothing else (no other local
 * path, no host); the global K_PATH_FONTS is never defined, another app may own it.
 */
class TcLibNoticeRenderer implements NoticePdfRenderer {
    public const FONT = 'learningreportsans';

    private string $vendorDir;
    private string $fontDir;

    public function __construct(?string $vendorDir = null, ?string $fontDir = null) {
        $appRoot = dirname(__DIR__, 3);
        $this->vendorDir = $vendorDir ?? $appRoot . '/vendor-scoped';
        $this->fontDir = $fontDir ?? $appRoot . '/fonts';
    }

    public function isAvailable(): bool {
        foreach (['.json', '.z', '.ctg.z'] as $ext) {
            if (!is_file($this->fontDir . '/' . self::FONT . $ext)) {
                return false;
            }
        }
        return is_file($this->vendorDir . '/autoload.php');
    }

    public function render(array $document): string {
        if (!$this->isAvailable()) {
            throw new \RuntimeException('The PDF library or its font is not installed');
        }
        require_once $this->vendorDir . '/autoload.php';
        $layout = new NoticePdfLayout($this->newPdf($document), $this->fontDir . '/' . self::FONT . '.json', $document['rtl']);
        return $layout->draw($document);
    }

    /**
     * @param array{title: string, created_at: int} $document
     */
    private function newPdf(array $document): Tcpdf {
        $fontDir = realpath($this->fontDir);
        $pdf = new Tcpdf('mm', true, true, true, '', null, [
            'allowedPaths' => [$fontDir !== false ? $fontDir : $this->fontDir],
            'markupAllowedPaths' => [],
            'allowedHosts' => [],
        ]);
        $pdf->enableDefaultPageContent(false);
        $pdf->setCreator('Nextcloud Learning');
        $pdf->setTitle($document['title']);
        $pdf->setDocCreationDate($document['created_at']);
        $pdf->setDocModificationDate($document['created_at']);
        return $pdf;
    }
}
