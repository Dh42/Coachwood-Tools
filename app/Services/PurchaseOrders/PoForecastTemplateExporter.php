<?php

namespace App\Services\PurchaseOrders;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * A blank starting point for the internal forecast spreadsheet PO Checker's
 * upload form accepts — just the fixed header row (columns A-C), matching
 * PoForecastXlsxParser's positional column reading exactly (col B = ASIN,
 * C = FCST — see that parser's own docblock). Deliberately has no weekly
 * order-date columns (D+): PoForecastXlsxExporter already appends one
 * automatically the first time a checked PO is exported back ("Download
 * Updated Forecast"), so a from-scratch file only ever needs these three
 * columns to begin with — one growing file from there, not something to
 * keep re-downloading.
 */
class PoForecastTemplateExporter
{
    public function export(): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['SKU', 'ASIN', 'FCST'], null, 'A1');
        foreach (range('A', 'C') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->getStyle('A1:C1')->getFont()->setBold(true);

        $outputPath = tempnam(sys_get_temp_dir(), 'po_forecast_template_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($outputPath);
        $content = file_get_contents($outputPath);
        @unlink($outputPath);

        return $content;
    }
}
