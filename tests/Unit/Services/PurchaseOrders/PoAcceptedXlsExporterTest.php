<?php

namespace Tests\Unit\Services\PurchaseOrders;

use App\Services\PurchaseOrders\PoAcceptedXlsExporter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class PoAcceptedXlsExporterTest extends TestCase
{
    protected function buildFixture(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['PO', 'Model number', 'Requested quantity', 'Accepted Quantity', 'Availability', 'Cost', 'Total accepted cost'], null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        $path = tempnam(sys_get_temp_dir(), 'po_export_test_').'.xls';
        IOFactory::createWriter($spreadsheet, 'Xls')->save($path);

        return $path;
    }

    public function test_export_writes_accepted_quantity_and_availability_per_row(): void
    {
        $original = $this->buildFixture([
            ['PO123', 'SKU-A', 10, '', ''],
            ['PO123', 'SKU-B', 4, '', ''],
        ]);

        $content = (new PoAcceptedXlsExporter)->export($original, [
            'SKU-A' => [0 => 10],
            'SKU-B' => [0 => 0],
        ]);

        $path = tempnam(sys_get_temp_dir(), 'po_export_out_').'.xls';
        file_put_contents($path, $content);
        $rows = IOFactory::load($path)->getActiveSheet()->toArray(null, false, false, false);

        $this->assertEquals(10, $rows[1][3]);
        $this->assertSame('AC - Accepted: In stock', $rows[1][4]);
        $this->assertEquals(0, $rows[2][3]);
        $this->assertSame('OS - Cancelled: Out of stock', $rows[2][4]);
    }

    /**
     * Regression for a real production bug found while debugging a
     * bulk-buy PO that Amazon silently refused to process after
     * re-upload, no error shown anywhere. Root-caused against the actual
     * generated file: every row had a real Accepted quantity but a
     * "Total accepted cost" of 0 — Amazon's own export computes "Total
     * requested cost" as Requested quantity x Cost as a plain static
     * number (not a live formula) at generation time, and "Total accepted
     * cost" the same way, but it's naturally 0 at export time since
     * nothing's been accepted yet. Only writing Accepted quantity and
     * Availability (as this exporter used to) leaves that stale and
     * internally inconsistent — every row showing units accepted next to
     * $0 total accepted cost is exactly the kind of thing an automated
     * importer would flag as invalid.
     */
    public function test_export_recomputes_total_accepted_cost_from_accepted_quantity_and_cost(): void
    {
        $original = $this->buildFixture([
            ['PO123', 'SKU-A', 10, '', '', 22, 0],
            ['PO123', 'SKU-B', 4, '', '', 7.5, 0],
        ]);

        $content = (new PoAcceptedXlsExporter)->export($original, [
            'SKU-A' => [0 => 10],
            'SKU-B' => [0 => 3],
        ]);

        $path = tempnam(sys_get_temp_dir(), 'po_export_out_').'.xls';
        file_put_contents($path, $content);
        $rows = IOFactory::load($path)->getActiveSheet()->toArray(null, false, false, false);

        $this->assertEquals(10, $rows[1][3]);
        $this->assertEquals(220, $rows[1][6]); // 10 x 22
        $this->assertEquals(3, $rows[2][3]);
        $this->assertEquals(22.5, $rows[2][6]); // 3 x 7.5
    }

    /**
     * Regression, same shape and same fix as PoForecastXlsxExporter's own
     * regression test: PhpSpreadsheet's writer recalculates every formula
     * in the workbook before saving by default, regardless of which cells
     * export() actually writes — a stray formula anywhere in an uploaded
     * file risks the same memory-exhaustion/timeout on export that a real
     * forecast file hit on save (`setPreCalculateFormulas(false)` fixes
     * both exporters the same way).
     */
    public function test_export_survives_a_whole_column_formula_reference_elsewhere_in_the_workbook(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['PO', 'Model number', 'Requested quantity', 'Accepted Quantity', 'Availability'], null, 'A1');
        $sheet->fromArray(['PO123', 'SKU-A', 10, '', ''], null, 'A2');
        $junk = $spreadsheet->createSheet();
        $junk->setTitle('rough work');
        $junk->fromArray(['x', 'y', 'z'], null, 'A1');
        $sheet->setCellValue('J50', "=IFERROR(VLOOKUP(A2,'rough work'!A:C,3,FALSE()),\"\")");

        $original = tempnam(sys_get_temp_dir(), 'po_export_test_').'.xls';
        IOFactory::createWriter($spreadsheet, 'Xls')->save($original);

        $content = (new PoAcceptedXlsExporter)->export($original, ['SKU-A' => [0 => 10]]);

        $path = tempnam(sys_get_temp_dir(), 'po_export_out_').'.xls';
        file_put_contents($path, $content);
        $rows = IOFactory::load($path)->getActiveSheet()->toArray(null, false, false, false);

        $this->assertSame(10, $rows[1][3]);
        $this->assertSame('AC - Accepted: In stock', $rows[1][4]);
    }
}
