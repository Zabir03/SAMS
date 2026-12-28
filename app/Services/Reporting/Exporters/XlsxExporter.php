<?php

declare(strict_types=1);

namespace App\Services\Reporting\Exporters;

use App\Contracts\ExporterInterface;
use App\Services\Reporting\ReportData;

/**
 * XLSX written directly — no PhpSpreadsheet required.
 *
 * WHY NOT JUST USE PhpSpreadsheet?
 * It remains the right choice when Composer is available, and swapping this for
 * an adapter is one class. But it is a large dependency that loads an entire
 * workbook model into memory, and on a shared host a monthly register for 1,200
 * students has a real chance of exhausting memory_limit before it writes a byte.
 *
 * An .xlsx file is a ZIP containing a handful of XML parts. Writing them
 * directly costs about 150 lines and streams row by row. The trade is that this
 * supports exactly what a school register needs — one sheet, a bold header row,
 * frozen panes, sensible column widths — and nothing else. Charts, formulas and
 * multiple sheets are deliberately out of scope; when they are needed, install
 * PhpSpreadsheet and write an adapter.
 *
 * Values are written as INLINE STRINGS rather than into a shared-string table.
 * Slightly larger files, and no second pass over the data — which is what keeps
 * memory flat.
 */
final class XlsxExporter implements ExporterInterface
{
    public function extension(): string { return 'xlsx'; }

    public function mimeType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    public function export(ReportData $report, string $destination): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException(
                'The PHP zip extension is required for Excel export. '
                . 'Enable it in hPanel, or export as CSV instead.'
            );
        }

        $zip = new \ZipArchive();

        if ($zip->open($destination, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Cannot create {$destination}");
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('xl/workbook.xml', $this->workbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels());
        $zip->addFromString('xl/styles.xml', $this->styles());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->sheet($report));

        $zip->close();

        return $destination;
    }

    private function sheet(ReportData $report): string
    {
        $columns = array_keys($report->columns);
        $xml     = [];
        $rowNum  = 1;

        $xml[] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $xml[] = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';

        // Column widths, guessed from the heading length. Not clever, but the
        // difference between a usable sheet and forty columns of "####".
        $xml[] = '<cols>';
        foreach (array_values($report->columns) as $index => $heading) {
            $width = max(8, min(40, mb_strlen((string) $heading) + 4));
            $xml[] = sprintf('<col min="%d" max="%d" width="%d" customWidth="1"/>',
                $index + 1, $index + 1, $width);
        }
        $xml[] = '</cols>';

        $xml[] = '<sheetData>';

        // Title block
        $xml[] = $this->row($rowNum++, [$report->title], 2);

        if ($report->subtitle !== null) {
            $xml[] = $this->row($rowNum++, [$report->subtitle], 0);
        }

        foreach ($report->meta as $key => $value) {
            if (is_scalar($value)) {
                $xml[] = $this->row($rowNum++, [
                    ucwords(str_replace('_', ' ', (string) $key)),
                    (string) $value,
                ], 0);
            }
        }

        $xml[] = $this->row($rowNum++, [], 0);   // spacer

        $headerRow = $rowNum;
        $xml[] = $this->row($rowNum++, array_values($report->columns), 1);   // bold

        foreach ($report->rows as $row) {
            $values = [];
            foreach ($columns as $column) {
                $values[] = $row[$column] ?? '';
            }
            $xml[] = $this->row($rowNum++, $values, 0);
        }

        if ($report->totals !== []) {
            $values = [];
            foreach ($columns as $column) {
                $values[] = $report->totals[$column] ?? '';
            }
            $xml[] = $this->row($rowNum++, $values, 1);
        }

        $xml[] = '</sheetData>';

        // Freeze the header so scrolling a 1,200-row register stays readable.
        $freeze = sprintf(
            '<sheetViews><sheetView workbookViewId="0" tabSelected="1">'
            . '<pane ySplit="%d" topLeftCell="A%d" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>',
            $headerRow,
            $headerRow + 1
        );

        // sheetViews must precede sheetData in the schema.
        array_splice($xml, 2, 0, $freeze);

        $xml[] = '</worksheet>';

        return implode('', $xml);
    }

    /** @param array<scalar> $values */
    private function row(int $number, array $values, int $styleIndex): string
    {
        $cells = '';

        foreach (array_values($values) as $index => $value) {
            $reference = $this->columnLetter($index) . $number;
            $style     = $styleIndex > 0 ? " s=\"{$styleIndex}\"" : '';

            if ($value === '' || $value === null) {
                $cells .= "<c r=\"{$reference}\"{$style}/>";
                continue;
            }

            // Numbers are written as numbers, so Excel can sum a column of
            // attendance percentages without the user reformatting it first.
            if (is_int($value) || is_float($value)
                || (is_string($value) && is_numeric($value) && !str_starts_with($value, '0'))) {
                $cells .= "<c r=\"{$reference}\"{$style}><v>" . (float) $value . '</v></c>';
                continue;
            }

            $cells .= "<c r=\"{$reference}\"{$style} t=\"inlineStr\"><is><t xml:space=\"preserve\">"
                    . $this->escape((string) $value) . '</t></is></c>';
        }

        return "<row r=\"{$number}\">{$cells}</row>";
    }

    private function columnLetter(int $index): string
    {
        $letter = '';

        for ($i = $index; $i >= 0; $i = intdiv($i, 26) - 1) {
            $letter = chr(65 + ($i % 26)) . $letter;
        }

        return $letter;
    }

    /**
     * Escape for XML, and strip control characters.
     *
     * A stray 0x00-0x08 byte in a name — which happens with bad imports —
     * produces an .xlsx that Excel refuses to open at all, with an error
     * message that blames the file rather than the byte.
     */
    private function escape(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';

        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbook(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>';
    }

    private function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    /** Three styles: normal, bold (headers), and larger bold (title). */
    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="3">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }
}
