<?php

namespace App\Services\PurchaseOrders;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Rewrites the original uploaded Amazon .xls with Accepted quantity /
 * Availability filled in per row — the file Amazon actually wants back.
 * Matches rows to accepted quantities by re-walking the original file in
 * its own row order and counting occurrences per SKU (line_index), the
 * same matching scheme the review form itself uses for
 * accepted[amazon_sku][index] fields.
 */
class PoAcceptedXlsExporter
{
    /**
     * @param  array<string, array<int, int>>  $acceptedBySkuAndIndex  amazon_sku => [line_index => accepted_qty]
     */
    public function export(string $originalXlsPath, array $acceptedBySkuAndIndex): string
    {
        $spreadsheet = IOFactory::load($originalXlsPath);
        $sheet = $spreadsheet->getActiveSheet();

        $maxCol = 0;
        for ($c = 1; $c <= 500; $c++) {
            $coord = Coordinate::stringFromColumnIndex($c).'1';
            $value = $sheet->cellExists($coord) ? $sheet->getCell($coord)->getValue() : null;
            if ($value === null || $value === '') {
                break;
            }
            $maxCol = $c;
        }

        $modelNumCol = null;
        $acceptedCol = null;
        $availCol = null;
        $costCol = null;
        $totalAcceptedCostCol = null;
        for ($c = 1; $c <= $maxCol; $c++) {
            $header = strtolower(trim((string) ($sheet->getCell(Coordinate::stringFromColumnIndex($c).'1')->getValue() ?? '')));
            if ($header === 'model number') {
                $modelNumCol = $c;
            }
            if ($header === 'accepted quantity') {
                $acceptedCol = $c;
            }
            if ($header === 'availability') {
                $availCol = $c;
            }
            if ($header === 'cost') {
                $costCol = $c;
            }
            if ($header === 'total accepted cost') {
                $totalAcceptedCostCol = $c;
            }
        }

        if ($modelNumCol !== null && $acceptedCol !== null) {
            $maxRow = min($sheet->getHighestRow(), 20000);
            $seen = [];
            for ($r = 2; $r <= $maxRow; $r++) {
                $coord = Coordinate::stringFromColumnIndex($modelNumCol).$r;
                $sku = trim((string) ($sheet->cellExists($coord) ? $sheet->getCell($coord)->getValue() : ''));
                if (! isset($acceptedBySkuAndIndex[$sku])) {
                    continue;
                }

                $index = $seen[$sku] ?? 0;
                $seen[$sku] = $index + 1;
                if (! array_key_exists($index, $acceptedBySkuAndIndex[$sku])) {
                    continue;
                }

                $qty = $acceptedBySkuAndIndex[$sku][$index];
                $sheet->getCell(Coordinate::stringFromColumnIndex($acceptedCol).$r)->setValue($qty);
                if ($availCol !== null) {
                    $sheet->getCell(Coordinate::stringFromColumnIndex($availCol).$r)->setValue(
                        $qty === 0 ? 'OS - Cancelled: Out of stock' : 'AC - Accepted: In stock'
                    );
                }
                // Amazon's own export computes "Total requested cost" as
                // Requested quantity x Cost, as a plain static number, not
                // a live formula — "Total accepted cost" is the same
                // computation against Accepted quantity, and was already
                // populated (usually 0, since nothing had been accepted
                // yet) at the moment Amazon generated the original file.
                // Only touching Accepted quantity/Availability and leaving
                // this stale produces an internally inconsistent file —
                // confirmed live against a real re-uploaded export: every
                // row showed a nonzero Accepted quantity next to a
                // "Total accepted cost" of 0, and Amazon's import silently
                // did nothing with no error shown. Recomputed here the same
                // way Amazon computed "Total requested cost" in the first
                // place, keeping the two columns consistent the way a
                // human filling out the sheet by hand would.
                if ($costCol !== null && $totalAcceptedCostCol !== null) {
                    $cost = $sheet->getCell(Coordinate::stringFromColumnIndex($costCol).$r)->getValue();
                    if (is_numeric($cost)) {
                        $sheet->getCell(Coordinate::stringFromColumnIndex($totalAcceptedCostCol).$r)->setValue(round($qty * (float) $cost, 2));
                    }
                }
            }
        }

        $outputPath = tempnam(sys_get_temp_dir(), 'po_export_').'.xls';
        $writer = IOFactory::createWriter($spreadsheet, 'Xls');
        // Same reasoning as PoForecastXlsxExporter: the writer recalculates
        // every formula in the workbook before saving by default
        // (BaseWriter::$preCalculateFormulas = true), regardless of which
        // cells this code actually touches — nothing written here depends
        // on a computed value, and a stray formula elsewhere in an
        // uploaded file (already confirmed to happen in a real forecast
        // file) would otherwise risk the same memory-exhaustion/timeout on
        // export that PoForecastXlsxExporter hit on save.
        $writer->setPreCalculateFormulas(false);
        $writer->save($outputPath);
        $content = file_get_contents($outputPath);
        @unlink($outputPath);

        return $content;
    }
}
