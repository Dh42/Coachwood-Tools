<?php

namespace App\Services\PriceMonitor;

use App\Models\Product;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Loads our real per-unit COGS into products.cogs from the ops team's
 * "Mix - MRP.xlsx" workbook ("FG Pipeline" sheet), as opposed to
 * products.cost, which is what Amazon pays us (Vendor Central catalog).
 *
 * The sheet is keyed by our FG SKU and lists each SKU on several rows
 * (main row plus alternate production runs — "Extended", "Nutrablend
 * Prod", etc. — some with different costs). Per the user, COGS is the
 * simple average of a SKU's positive "Total COGS (USD)" values. That total
 * is in USD, built by the sheet from CAD inputs × its own "Exchange Rate:"
 * cell (CAD→USD), so it's converted back to CAD with that same rate to
 * compare with Amazon's CAD figures.
 *
 * Formula cells are read from Excel's cached results (the workbook is
 * ~4MB of cross-sheet formulas; recalculating it takes minutes and could
 * disagree with what the user sees in Excel).
 */
class MrpCogsImporter
{
    public const SHEET = 'FG Pipeline';

    /**
     * ASINs whose Amazon vendor SKU doesn't match the FG SKU (or has no SKU
     * at all). Matched by product line/flavour/size and confirmed by the
     * user 2026-10-19. Everything else matches products.sku exactly.
     */
    public const SKU_OVERRIDES = [
        'B07GRFC5MM' => '001-700MB',
        'B075TGNPY7' => '001-140MB',
        'B07C3JPPNL' => '001-315.01',
        'B07C1VKBRK' => '071-100WV',
        'B07C1D578J' => '070-100WC',
        'B0172CTFJU' => '070-816.01',
        'B07CBRYNVY' => '071-816.01',
        'B07BDQBTNY' => '300-306PC',
        'B07BDPZGDK' => '300-306PB',
        'B07C1RK942' => '210-PAPCT',
        'B07C1RP3KN' => '067-825-NSF',
        'B07C1VGW5N' => '068-825-NSF',
        'B07C1RPF5Z' => '051-1800V',
        'B07CBQM1XY' => '051-1800V',
        'B07C1VKFWK' => '050-1800C',
        'B08GCW4LG2' => '080-300',
        'B0929Q92Z5' => '011-07RT',
        'B0CWLQ53WD' => '011-07PL',
        'B0929QRP3Q' => '011-07WF',
        'B0929PZ9N5' => '011-07MB',
    ];

    private const HEADER_ROW = 3;

    private const SKU_HEADER = 'FG SKU';

    private const COGS_HEADER = 'Total COGS (USD)';

    private const RATE_LABEL = 'Exchange Rate:';

    /**
     * @return array{rate: float, by_sku: array<string, array{cogs_cad: float, rows: int}>}
     */
    public function parse(string $path): array
    {
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([self::SHEET]);
        $sheet = $reader->load($path)->getSheetByName(self::SHEET)
            ?? throw new RuntimeException('No "'.self::SHEET.'" sheet in that workbook.');

        $rate = $this->exchangeRate($sheet);
        $skuCol = $this->findColumn($sheet, self::SKU_HEADER);
        $cogsCol = $this->findColumn($sheet, self::COGS_HEADER);

        $totals = [];
        for ($row = self::HEADER_ROW + 1, $last = $sheet->getHighestDataRow(); $row <= $last; $row++) {
            $sku = strtoupper(trim((string) $this->value($sheet, $skuCol.$row)));
            $usd = $this->value($sheet, $cogsCol.$row);
            if ($sku === '' || ! is_numeric($usd) || (float) $usd <= 0) {
                continue;
            }
            $totals[$sku][] = (float) $usd;
        }

        $bySku = [];
        foreach ($totals as $sku => $values) {
            $bySku[$sku] = ['cogs_cad' => round(array_sum($values) / count($values) / $rate, 2), 'rows' => count($values)];
        }

        return ['rate' => $rate, 'by_sku' => $bySku];
    }

    /**
     * Pairs each product with its FG SKU's COGS. Doesn't write anything.
     *
     * @param  array<string, array{cogs_cad: float, rows: int}>  $bySku
     * @return array{matched: array<int, array{product: Product, fg_sku: string, old: ?float, new: float}>, unmatched: array<int, Product>}
     */
    public function match(array $bySku): array
    {
        $matched = [];
        $unmatched = [];
        foreach (Product::orderBy('asin')->get() as $product) {
            $fgSku = strtoupper(self::SKU_OVERRIDES[$product->asin] ?? trim((string) $product->sku));
            if ($fgSku === '' || ! isset($bySku[$fgSku])) {
                $unmatched[] = $product;

                continue;
            }
            $matched[] = [
                'product' => $product,
                'fg_sku' => $fgSku,
                'old' => $product->cogs === null ? null : (float) $product->cogs,
                'new' => $bySku[$fgSku]['cogs_cad'],
            ];
        }

        return ['matched' => $matched, 'unmatched' => $unmatched];
    }

    private function exchangeRate(Worksheet $sheet): float
    {
        foreach ($sheet->getRowIterator(1, 1) as $row) {
            $foundLabel = false;
            foreach ($row->getCellIterator() as $cell) {
                $value = $this->value($sheet, $cell->getCoordinate());
                if ($foundLabel && is_numeric($value) && (float) $value > 0) {
                    return (float) $value;
                }
                $foundLabel = $foundLabel || trim((string) $value) === self::RATE_LABEL;
            }
        }

        throw new RuntimeException('Couldn\'t find the "'.self::RATE_LABEL.'" rate on row 1 of "'.self::SHEET.'".');
    }

    private function findColumn(Worksheet $sheet, string $header): string
    {
        foreach ($sheet->getRowIterator(self::HEADER_ROW, self::HEADER_ROW) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if (trim((string) $cell->getValue()) === $header) {
                    return $cell->getColumn();
                }
            }
        }

        throw new RuntimeException('No "'.$header.'" column on row '.self::HEADER_ROW.' of "'.self::SHEET.'".');
    }

    /** A cell's displayed value: Excel's cached result for formulas, the raw value otherwise. */
    private function value(Worksheet $sheet, string $coordinate): mixed
    {
        $cell = $sheet->getCell($coordinate);

        return $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
    }
}
