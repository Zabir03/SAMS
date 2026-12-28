<?php

declare(strict_types=1);

namespace App\Services\Reporting;

/**
 * One report's worth of data, in a shape every exporter understands.
 *
 * ROWS ARE AN ITERABLE, NOT AN ARRAY. A monthly register for a large school is
 * thousands of rows, and materialising them all before writing the first byte
 * is how an export dies with "allowed memory size exhausted" on a shared host.
 * A generator lets CSV stream straight to output with the row count bounded by
 * the database cursor rather than by RAM.
 */
final class ReportData
{
    /**
     * @param array<string,string>  $columns key => heading
     * @param iterable<array>       $rows
     * @param array<string,mixed>   $meta    school name, period, generated at
     * @param array<string,mixed>   $totals  optional summary row
     */
    public function __construct(
        public readonly string $title,
        public readonly array $columns,
        public readonly iterable $rows,
        public readonly array $meta = [],
        public readonly array $totals = [],
        public readonly ?string $subtitle = null,
    ) {}

    /** @return array<array> Materialise — for small reports and for tests. */
    public function toArray(): array
    {
        return is_array($this->rows) ? $this->rows : iterator_to_array($this->rows, false);
    }
}
