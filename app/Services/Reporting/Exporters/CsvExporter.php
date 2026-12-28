<?php

declare(strict_types=1);

namespace App\Services\Reporting\Exporters;

use App\Contracts\ExporterInterface;
use App\Services\Reporting\ReportData;

/**
 * CSV, written a row at a time.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * CSV FORMULA INJECTION — the vulnerability people forget CSV even has.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * A student named  =cmd|'/c calc'!A1  is a perfectly valid string in the
 * database and harmless on a web page. Written into a CSV and opened in Excel,
 * the leading `=` makes it a FORMULA, and Excel's DDE handling will offer to
 * run it. The attack needs no vulnerability in this application at all — the
 * spreadsheet does the work.
 *
 * Anything beginning with = + - @ TAB or CR is therefore prefixed with a single
 * quote, which Excel treats as "this is text". The visible value is unchanged
 * for every legitimate name, and the dangerous ones stop being executable.
 *
 * The BOM is deliberate too: without it, Excel on Windows mangles every
 * non-ASCII name in the school.
 */
final class CsvExporter implements ExporterInterface
{
    private const DANGEROUS_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public function extension(): string { return 'csv'; }
    public function mimeType(): string  { return 'text/csv; charset=utf-8'; }

    public function export(ReportData $report, string $destination): string
    {
        $handle = fopen($destination, 'wb');

        if ($handle === false) {
            throw new \RuntimeException("Cannot write to {$destination}");
        }

        // UTF-8 BOM, so Excel does not mangle Indian names.
        fwrite($handle, "\xEF\xBB\xBF");

        $this->writeMeta($handle, $report);

        fputcsv($handle, array_values($report->columns));

        foreach ($report->rows as $row) {
            fputcsv($handle, $this->sanitiseRow($row, array_keys($report->columns)));
        }

        if ($report->totals !== []) {
            fputcsv($handle, []);
            fputcsv($handle, $this->sanitiseRow($report->totals, array_keys($report->columns)));
        }

        fclose($handle);

        return $destination;
    }

    /** Stream straight to the client without touching disk. */
    public function stream(ReportData $report): void
    {
        $handle = fopen('php://output', 'wb');

        fwrite($handle, "\xEF\xBB\xBF");
        $this->writeMeta($handle, $report);
        fputcsv($handle, array_values($report->columns));

        foreach ($report->rows as $row) {
            fputcsv($handle, $this->sanitiseRow($row, array_keys($report->columns)));

            // Push each row out rather than accumulating an output buffer, so
            // memory stays flat regardless of row count.
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        }

        fclose($handle);
    }

    private function writeMeta($handle, ReportData $report): void
    {
        fputcsv($handle, [$this->sanitise($report->title)]);

        if ($report->subtitle !== null) {
            fputcsv($handle, [$this->sanitise($report->subtitle)]);
        }

        foreach ($report->meta as $key => $value) {
            if (is_scalar($value)) {
                fputcsv($handle, [ucwords(str_replace('_', ' ', (string) $key)), $this->sanitise((string) $value)]);
            }
        }

        fputcsv($handle, []);
    }

    /** @param array<string> $columns */
    private function sanitiseRow(array $row, array $columns): array
    {
        $out = [];

        foreach ($columns as $column) {
            $out[] = $this->sanitise((string) ($row[$column] ?? ''));
        }

        return $out;
    }

    private function sanitise(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        foreach (self::DANGEROUS_PREFIXES as $prefix) {
            if (str_starts_with($value, $prefix)) {
                return "'" . $value;
            }
        }

        return $value;
    }
}
