<?php

namespace App\Services\PriceMonitor;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Parses a real, unmodified Vendor Central bulk listing export (.xlsm/.xlsx)
 * — the same template the SP-API Listings Items API uses, not a custom
 * format we invented. One sheet per product type ("Template-DRINK_FLAVORED",
 * etc.), matching this app's own products.type values directly.
 *
 * Each sheet self-describes its own row layout in a metadata cell on row 1
 * (a `settings=...` query string containing labelRow/attributeRow/dataRow)
 * — read from there rather than hardcoded, since row numbers are Amazon's
 * to change between template versions, not ours to guess. Confirmed live
 * against a real 175-row/9-sheet export: labelRow=3, attributeRow=4,
 * dataRow=7 consistently, but this parser never assumes that holds.
 *
 * Identity/pricing columns are looked up by their technical attribute name
 * (e.g. "merchant_suggested_asin#1.value") on the declared attributeRow,
 * not by column letter — confirmed live that the letter shifts per sheet
 * (different categories have different attribute counts ahead of pricing)
 * while the attribute names themselves stay constant everywhere.
 *
 * The single catalog parser for the whole app — this used to require both
 * ASIN and SKU and be scoped to Price Monitor's own needs only (list_price/
 * cost), which silently dropped 45 of 178 real rows on a real export
 * (mostly variation parents, which never carry a SKU). The Amazon Sales
 * Tracking tool needed all 178, including parents, and originally got a
 * second, separate parser+import pipeline built for it — a real mistake,
 * caught and reversed (2026-09-23): parsing the *same* file twice through
 * two different pipelines is exactly the "catalog managed in several
 * places" problem to avoid. ASIN is now the only required field, and
 * `is_parent`/`brand`/`flavor` were added here so this one parser serves
 * both tools' needs — see PriceMonitorProductController::import(), which
 * now also drives Amazon Sales Tracking's catalog-attributes upsert and
 * group seeding from this same parse, in the same request.
 */
class VendorCentralCatalogImportParser
{
    private const ATTRIBUTE_KEYS = [
        'sku' => 'vendor_sku#1.value',
        'product_type' => 'product_type#1.value',
        'title' => 'item_name#1.value',
        'asin' => 'merchant_suggested_asin#1.value',
        'list_price' => 'list_price#1.value',
        'cost' => 'cost_price#1.value',
        'parentage_level' => 'parentage_level#1.value',
        'brand' => 'brand#1.value',
        'flavor' => 'flavor#1.value',
    ];

    /**
     * @return array<int, array{asin: string, sku: ?string, title: string, product_type: string, list_price: ?float, cost: ?float, is_parent: bool, brand: ?string, flavor: ?string}>
     */
    public function parse(string $path): array
    {
        $spreadsheet = IOFactory::load($path);

        // Last-wins on a duplicate ASIN across sheets — confirmed live this
        // isn't structurally impossible even though no real export has hit it.
        $rows = [];
        foreach ($spreadsheet->getSheetNames() as $name) {
            if (! str_starts_with($name, 'Template-')) {
                continue;
            }

            foreach ($this->parseSheet($spreadsheet->getSheetByName($name)) as $row) {
                $rows[$row['asin']] = $row;
            }
        }

        return array_values($rows);
    }

    /** @return array<int, array{asin: string, sku: ?string, title: string, product_type: string, list_price: ?float, cost: ?float, is_parent: bool, brand: ?string, flavor: ?string}> */
    private function parseSheet(Worksheet $sheet): array
    {
        $meta = $this->readTemplateSettings($sheet);
        if ($meta === null) {
            return [];
        }

        $columnMap = $this->buildColumnMap($sheet, $meta['attributeRow']);
        if (! isset($columnMap['asin'])) {
            return [];
        }

        $rows = [];
        $highestRow = $sheet->getHighestDataRow();
        for ($row = $meta['dataRow']; $row <= $highestRow; $row++) {
            $asin = trim((string) $sheet->getCell($columnMap['asin'].$row)->getValue());
            if ($asin === '') {
                continue;
            }

            $sku = $this->normalizeSku($this->stringOrNull($columnMap['sku'] ?? null, $sheet, $row));
            $parentageLevel = $this->stringOrNull($columnMap['parentage_level'] ?? null, $sheet, $row);

            $rows[] = [
                'asin' => strtoupper($asin),
                'sku' => $sku,
                'title' => trim((string) ($columnMap['title'] ? $sheet->getCell($columnMap['title'].$row)->getValue() : '')),
                'product_type' => $this->normalizeType((string) ($columnMap['product_type'] ? $sheet->getCell($columnMap['product_type'].$row)->getValue() : '')),
                'list_price' => $this->numericOrNull($columnMap['list_price'] ?? null, $sheet, $row),
                'cost' => $this->numericOrNull($columnMap['cost'] ?? null, $sheet, $row),
                'is_parent' => $parentageLevel === 'Parent',
                'brand' => $this->stringOrNull($columnMap['brand'] ?? null, $sheet, $row),
                'flavor' => $this->stringOrNull($columnMap['flavor'] ?? null, $sheet, $row),
            ];
        }

        return $rows;
    }

    /**
     * @return array{labelRow: int, attributeRow: int, dataRow: int}|null
     */
    private function readTemplateSettings(Worksheet $sheet): ?array
    {
        foreach ($sheet->getRowIterator(1, 1) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $value = (string) $cell->getValue();
                if (! str_starts_with($value, 'settings=')) {
                    continue;
                }

                parse_str(substr($value, strlen('settings=')), $parts);
                if (! isset($parts['labelRow'], $parts['attributeRow'], $parts['dataRow'])) {
                    return null;
                }

                return [
                    'labelRow' => (int) $parts['labelRow'],
                    'attributeRow' => (int) $parts['attributeRow'],
                    'dataRow' => (int) $parts['dataRow'],
                ];
            }
        }

        return null;
    }

    /** @return array<string, string> our field name => column letter */
    private function buildColumnMap(Worksheet $sheet, int $attributeRow): array
    {
        $wanted = array_flip(self::ATTRIBUTE_KEYS);
        $highestColIndex = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        $map = [];
        for ($col = 1; $col <= $highestColIndex; $col++) {
            $colLetter = Coordinate::stringFromColumnIndex($col);
            $attributeKey = $sheet->getCell($colLetter.$attributeRow)->getValue();
            if (isset($wanted[$attributeKey])) {
                $map[$wanted[$attributeKey]] = $colLetter;
            }
        }

        return $map;
    }

    private function numericOrNull(?string $colLetter, Worksheet $sheet, int $row): ?float
    {
        if ($colLetter === null) {
            return null;
        }

        $value = $sheet->getCell($colLetter.$row)->getValue();

        return is_numeric($value) ? (float) $value : null;
    }

    private function stringOrNull(?string $colLetter, Worksheet $sheet, int $row): ?string
    {
        if ($colLetter === null) {
            return null;
        }

        $value = trim((string) $sheet->getCell($colLetter.$row)->getValue());

        return $value === '' ? null : $value;
    }

    /**
     * A real, live-found source-file data-quality bug: several Vendor
     * Central item numbers used as `vendor_sku` come back from the export
     * with floating-point noise baked into the cell's own string value —
     * confirmed live, `6001030.01` actually reads as the literal string
     * `6001030.0099999998`. The cell's declared type is `s` (string), not
     * numeric, so this is a source-data defect to clean up here, not a
     * PhpSpreadsheet numeric-cell-formatting issue.
     */
    private function normalizeSku(?string $sku): ?string
    {
        if ($sku !== null && is_numeric($sku) && str_contains($sku, '.') && strlen(substr(strrchr($sku, '.'), 1)) > 2) {
            return sprintf('%.2f', (float) $sku);
        }

        return $sku;
    }

    /**
     * Amazon's real product-type values are always UPPER_SNAKE_CASE (e.g.
     * PROTEIN_SUPPLEMENT_POWDER). Normalizing here — rather than trusting the
     * cell verbatim — guards against a hand-edited/corrupted export cell
     * producing a value (e.g. one with a stray space) that products.type
     * would then carry but Amazon's Product Type Definitions API would 404
     * on, as cdq:sync-schemas surfaces nightly.
     */
    private function normalizeType(string $value): string
    {
        return strtoupper(preg_replace('/\s+/', '_', trim($value)));
    }
}
