<?php

namespace App\Services\PurchaseOrders;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Appends this PO's accepted-quantity contribution to a staff-uploaded
 * forecast spreadsheet, writing into the original workbook (formatting
 * intact) rather than generating a fresh file — matches PoAcceptedXlsExporter's
 * cellExists()-probed bounds approach (not getHighestColumn(), which can
 * over-report on a hand-edited-weekly file with stray formatted-but-empty
 * cells) and the legacy exporter's two-column shape: a dated column with
 * this PO's added units per ASIN, and a running "Total Ordered This Month"
 * column summing every weekly-order column plus the new one. Weekly-order
 * columns start at D (index 4) — see PoForecastXlsxParser's own docblock
 * for the current fixed layout (A=SKU, B=ASIN, C=FCST, D+=weekly).
 */
class PoForecastXlsxExporter
{
    /** @param  array<string, int>  $acceptedByAsin  ASIN => total accepted units to add this month */
    public function export(string $originalXlsxPath, array $acceptedByAsin, string $dateHeader): string
    {
        $spreadsheet = IOFactory::load($originalXlsxPath);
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

        $newCol = $maxCol + 1;
        $totalCol = $newCol + 1;
        $sheet->getCell(Coordinate::stringFromColumnIndex($newCol).'1')->setValue($dateHeader);
        $sheet->getCell(Coordinate::stringFromColumnIndex($totalCol).'1')->setValue('Total Ordered This Month');

        $maxRow = min($sheet->getHighestRow(), 20000);
        for ($r = 2; $r <= $maxRow; $r++) {
            $asinCoord = Coordinate::stringFromColumnIndex(2).$r;
            $asin = strtoupper(trim((string) ($sheet->cellExists($asinCoord) ? $sheet->getCell($asinCoord)->getValue() : '')));
            $qty = $acceptedByAsin[$asin] ?? 0;
            if ($qty) {
                $sheet->getCell(Coordinate::stringFromColumnIndex($newCol).$r)->setValue($qty);
            }

            $total = 0;
            for ($c = 4; $c <= $newCol; $c++) {
                $value = $sheet->getCell(Coordinate::stringFromColumnIndex($c).$r)->getValue();
                if (is_numeric($value)) {
                    $total += (float) $value;
                }
            }
            if ($total) {
                $sheet->getCell(Coordinate::stringFromColumnIndex($totalCol).$r)->setValue($total);
            }
        }

        $outputPath = tempnam(sys_get_temp_dir(), 'po_forecast_export_').'.xlsx';
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        // The Xlsx writer recalculates every formula in the workbook
        // before saving by default (BaseWriter::$preCalculateFormulas =
        // true) — nothing this exporter writes depends on a computed
        // value, but a real staff forecast file can carry a leftover
        // formula elsewhere in the sheet (confirmed live: a VLOOKUP
        // against a whole-column range on another sheet, the same one
        // that forced PoForecastXlsxParser to disable calculateFormulas
        // on read — this timed out/exhausted memory on *save* the same
        // way, since the writer's precalculation hits the exact same
        // formula regardless of which cells this code actually touches).
        $writer->setPreCalculateFormulas(false);
        $writer->save($outputPath);
        $content = file_get_contents($outputPath);
        @unlink($outputPath);

        return $content;
    }
}
