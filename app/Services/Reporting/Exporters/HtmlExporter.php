<?php

declare(strict_types=1);

namespace App\Services\Reporting\Exporters;

use App\Contracts\ExporterInterface;
use App\Services\Reporting\ReportData;

/**
 * Print-optimised HTML, and the PDF fallback.
 *
 * ON PDF: Dompdf is the right library when Composer is available, and
 * PdfExporter wraps it when present. When it is not, this is what a school
 * gets — and it is not a consolation prize. Browser "Print to PDF" produces
 * better typography than Dompdf, honours @page rules correctly, and costs no
 * server memory at all. For a monthly register the browser is arguably the
 * better renderer.
 *
 * Every value is escaped. A report is exactly where injected markup would land
 * in front of a head teacher.
 */
final class HtmlExporter implements ExporterInterface
{
    public function extension(): string { return 'html'; }
    public function mimeType(): string  { return 'text/html; charset=utf-8'; }

    public function export(ReportData $report, string $destination): string
    {
        file_put_contents($destination, $this->render($report));

        return $destination;
    }

    public function render(ReportData $report): string
    {
        $e = static fn(mixed $v): string
            => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = [];
        $html[] = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
        $html[] = '<title>' . $e($report->title) . '</title>';
        $html[] = '<style>' . $this->css() . '</style></head><body>';

        $html[] = '<header class="report-header">';
        $html[] = '<h1>' . $e($report->meta['school'] ?? 'School') . '</h1>';
        $html[] = '<h2>' . $e($report->title) . '</h2>';

        if ($report->subtitle !== null) {
            $html[] = '<p class="subtitle">' . $e($report->subtitle) . '</p>';
        }

        $html[] = '<dl class="meta">';
        foreach ($report->meta as $key => $value) {
            if (is_scalar($value) && $key !== 'school') {
                $html[] = '<div><dt>' . $e(ucwords(str_replace('_', ' ', (string) $key)))
                        . '</dt><dd>' . $e($value) . '</dd></div>';
            }
        }
        $html[] = '</dl></header>';

        $html[] = '<table><thead><tr>';
        foreach ($report->columns as $heading) {
            $html[] = '<th>' . $e($heading) . '</th>';
        }
        $html[] = '</tr></thead><tbody>';

        $columns = array_keys($report->columns);

        foreach ($report->rows as $row) {
            $html[] = '<tr>';
            foreach ($columns as $column) {
                $value = $row[$column] ?? '';
                $class = $this->statusClass((string) $value);
                $html[] = '<td' . ($class !== '' ? ' class="' . $class . '"' : '') . '>' . $e($value) . '</td>';
            }
            $html[] = '</tr>';
        }

        $html[] = '</tbody>';

        if ($report->totals !== []) {
            $html[] = '<tfoot><tr>';
            foreach ($columns as $column) {
                $html[] = '<th>' . $e($report->totals[$column] ?? '') . '</th>';
            }
            $html[] = '</tr></tfoot>';
        }

        $html[] = '</table>';
        $html[] = '<footer><p>Generated ' . $e(date('j M Y, H:i'))
                . ' &middot; ' . $e($report->meta['school'] ?? '') . '</p></footer>';
        $html[] = '<script>if (location.hash === "#print") { window.print(); }</script>';
        $html[] = '</body></html>';

        return implode("\n", $html);
    }

    /** Register-specific status shading, single letters kept legible in print. */
    private function statusClass(string $value): string
    {
        return match ($value) {
            'A'  => 'st-absent',
            'L'  => 'st-leave',
            'H'  => 'st-half',
            'T'  => 'st-late',
            '—'  => 'st-none',
            default => '',
        };
    }

    private function css(): string
    {
        return <<<'CSS'
        :root { --ink:#1a1a1a; --muted:#666; --line:#d4d4d4; }
        * { box-sizing: border-box; }
        body { font-family: "Segoe UI", system-ui, sans-serif; color: var(--ink);
               margin: 24px; font-size: 13px; }
        .report-header { border-bottom: 2px solid var(--ink); padding-bottom: 12px; margin-bottom: 16px; }
        h1 { font-size: 20px; margin: 0 0 2px; letter-spacing: .3px; }
        h2 { font-size: 15px; margin: 0; font-weight: 600; color: var(--muted); }
        .subtitle { margin: 4px 0 0; color: var(--muted); }
        dl.meta { display: flex; flex-wrap: wrap; gap: 6px 28px; margin: 10px 0 0; }
        dl.meta div { display: flex; gap: 6px; }
        dl.meta dt { font-weight: 600; margin: 0; }
        dl.meta dd { margin: 0; color: var(--muted); }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid var(--line); padding: 4px 6px; text-align: left; }
        thead th { background: #f2f2f2; font-weight: 700; white-space: nowrap; }
        tfoot th { background: #f8f8f8; }
        tbody tr:nth-child(even) { background: #fafafa; }
        td.st-absent { background: #ffe1e1; font-weight: 700; }
        td.st-leave  { background: #e5efff; }
        td.st-half   { background: #fff4d6; }
        td.st-late   { background: #f0e6ff; }
        td.st-none   { color: #bbb; }
        footer { margin-top: 14px; color: var(--muted); font-size: 11px; }

        /* Landscape, because a month grid does not fit portrait. Headers repeat
           on every page, and rows are never split across a page break. */
        @page { size: A4 landscape; margin: 12mm; }
        @media print {
            body { margin: 0; font-size: 11px; }
            thead { display: table-header-group; }
            tr { page-break-inside: avoid; }
            footer { position: fixed; bottom: 0; }
        }
        CSS;
    }
}
