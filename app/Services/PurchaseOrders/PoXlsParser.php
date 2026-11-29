<?php

namespace App\Services\PurchaseOrders;

use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Parses an Amazon Vendor Central POItemExport .xls/.xlsx into rows grouped
 * by Amazon SKU ("Model number"), matching the legacy parseXls() +
 * groupPoRows(). Uses PhpSpreadsheet directly — the legacy tool's
 * Python/pandas-first, PhpSpreadsheet-fallback dance existed because PHP's
 * xls support used to be shakier; a modern PhpSpreadsheet handles both
 * formats directly, so there's only one path here, not two.
 */
class PoXlsParser
{
    /**
     * @return array<string, array<int, array{po: string, product: string, asin: string, qty: int, ship_to: string, window_start: ?Carbon, window_end: ?Carbon, external_id: string, cost: float}>>
     */
    public function parseGroupedBySku(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();

        // Bound the read to the sheet's real data extent, and never
        // recalculate formulas. Two independent, real-world Excel footguns
        // otherwise blow the PHP memory limit on toArray()'s default
        // "A1:{highestColumn}{highestRow}": (1) column/row *formatting*
        // (widths, borders) applied across a whole column/sheet — common
        // from "select all, format" — inflates getHighestColumn()/Row() far
        // past any real data (confirmed live: a real POItemExport-shaped
        // file with such formatting reported a highest column near Excel's
        // absolute max), even though no data exists out there; and (2) a
        // stray formula cell (e.g. a leftover VLOOKUP against a whole-column
        // range on another sheet) forces PhpSpreadsheet to evaluate that
        // huge range if calculateFormulas isn't disabled. This parser never
        // needs live-calculated values — a plain data export/upload — so
        // reading the file's own last-saved cached values is correct, not
        // just safe.
        $range = 'A1:'.$sheet->getHighestDataColumn().$sheet->getHighestDataRow();
        $data = $sheet->rangeToArray($range, null, false, true, false);

        if (empty($data)) {
            return [];
        }

        $headers = array_map(fn ($v) => trim((string) $v), $data[0]);
        $grouped = [];

        for ($i = 1, $n = count($data); $i < $n; $i++) {
            $row = [];
            foreach ($headers as $j => $header) {
                $row[$header] = $data[$i][$j] ?? null;
            }

            $amazonSku = trim((string) ($row['Model number'] ?? ''));
            if ($amazonSku === '') {
                continue;
            }

            // A cell PhpSpreadsheet couldn't resolve to a cached value with
            // calculateFormulas disabled above reads back as its own raw
            // formula text — not a real ASIN, and po_import_lines.asin is
            // varchar(20) (a real ASIN is always exactly 10 characters), so
            // an unguarded formula string 500s the insert (confirmed
            // against a real file with exactly this shape of leftover
            // formula, in the sibling forecast parser this one shares the
            // fix with).
            $asin = strtoupper(trim((string) ($row['ASIN'] ?? '')));
            if (str_starts_with($asin, '=') || strlen($asin) > 20) {
                $asin = '';
            }

            $grouped[$amazonSku][] = [
                'po' => (string) ($row['PO'] ?? ''),
                'product' => (string) ($row['Product name'] ?? ''),
                'asin' => $asin,
                'qty' => (int) ($row['Requested quantity'] ?? 0),
                'ship_to' => (string) ($row['Ship-to location'] ?? ''),
                'window_start' => $this->parseWindowDate($row['Window start'] ?? null),
                'window_end' => $this->parseWindowDate($row['Window end'] ?? null),
                'external_id' => (string) ($row['External ID'] ?? ''),
                'cost' => (float) ($row['Cost'] ?? 0),
            ];
        }

        return $grouped;
    }

    /**
     * Ported from parseWindowDate() — handles Excel's numeric date serials
     * (from a real .xls cell) and string dates, trying the exact 'd/M/Y'
     * format Amazon's export uses before a generic parse. The original
     * legacy PhpSpreadsheet fallback path silently produced null here
     * because the generic DateTime constructor rejected a slash-separated,
     * month-name date string ("23/Oct/2026") that createFromFormat('d/M/Y')
     * handles correctly — this is why the explicit format attempt comes
     * first, not as an afterthought.
     */
    public function parseWindowDate(mixed $value): ?Carbon
    {
        if (is_numeric($value)) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject($value));
            } catch (\Throwable) {
                return null;
            }
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        $fromFormat = \DateTime::createFromFormat('d/M/Y', $str);
        if ($fromFormat !== false) {
            return Carbon::instance($fromFormat);
        }

        try {
            return Carbon::parse($str);
        } catch (\Throwable) {
            return null;
        }
    }
}
