<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Reporting\ReportData;

/**
 * Renders a report into a downloadable format.
 *
 * Every exporter takes the SAME ReportData. Adding a format is one class; it
 * never means rewriting the query that produced the numbers, which is how
 * report formats quietly drift apart and start disagreeing with each other.
 */
interface ExporterInterface
{
    /** Render to a file, returning the absolute path. */
    public function export(ReportData $report, string $destination): string;

    public function extension(): string;

    public function mimeType(): string;
}
