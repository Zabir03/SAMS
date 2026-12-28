<?php

declare(strict_types=1);

namespace App\Services\Reporting\Exporters;

use App\Contracts\ExporterInterface;
use App\Services\Reporting\ReportData;

/**
 * PDF via Dompdf when it is installed; print-ready HTML when it is not.
 *
 * Same pattern as the JWT signer: prefer the library, degrade to something that
 * genuinely works rather than failing. `composer require dompdf/dompdf` turns
 * this into real PDF output with no code change.
 *
 * The honest note in isAvailable(): a monthly register for a large school is a
 * table of ~1,200 rows by ~26 columns. Dompdf builds the entire layout tree in
 * memory before writing anything, and on a 128 MB shared host that is a real
 * risk. This is precisely why anything large goes through the ASYNC path, where
 * a CLI process has different limits — not as an optimisation, but as the
 * difference between a report and a white page.
 */
final class PdfExporter implements ExporterInterface
{
    public function __construct(private readonly HtmlExporter $html = new HtmlExporter()) {}

    public static function isAvailable(): bool
    {
        return class_exists(\Dompdf\Dompdf::class);
    }

    public function extension(): string
    {
        return self::isAvailable() ? 'pdf' : 'html';
    }

    public function mimeType(): string
    {
        return self::isAvailable() ? 'application/pdf' : 'text/html; charset=utf-8';
    }

    public function export(ReportData $report, string $destination): string
    {
        $markup = $this->html->render($report);

        if (!self::isAvailable()) {
            // Rewrite the extension rather than writing HTML into a .pdf file —
            // a browser would download it and then fail to open it, which is a
            // worse experience than an honest .html.
            $destination = preg_replace('/\.pdf$/', '.html', $destination) ?? $destination;
            file_put_contents($destination, $markup);

            return $destination;
        }

        $dompdf = new \Dompdf\Dompdf([
            'isRemoteEnabled'      => false,   // never fetch remote assets from a report
            'isHtml5ParserEnabled' => true,
            'defaultPaperSize'     => 'a4',
            'defaultPaperOrientation' => 'landscape',
        ]);

        $dompdf->loadHtml($markup, 'UTF-8');
        $dompdf->render();

        file_put_contents($destination, $dompdf->output());

        return $destination;
    }
}
