<?php

namespace Tests\Unit\Services\PurchaseOrders;

use App\Services\PurchaseOrders\PoForecastXlsxExporter;
use App\Services\PurchaseOrders\PoForecastXlsxParser;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class PoForecastXlsxParserTest extends TestCase
{
    /** Mirrors the current fixed-column layout: A=SKU, B=ASIN, C=FCST, D+=weekly orders. */
    protected function buildFixture(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['SKU', 'ASIN', 'FCST', 'Wk1', 'Wk2', 'Wk3'], null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        $path = tempnam(sys_get_temp_dir(), 'fc_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        return $path;
    }

    public function test_parse_maps_fixed_columns_by_index(): void
    {
        $path = $this->buildFixture([
            ['SKU1', 'B0TESTASIN', 307, 100, 50, 0],
        ]);

        $result = (new PoForecastXlsxParser)->parse($path);

        $this->assertArrayHasKey('B0TESTASIN', $result);
        $this->assertSame(307.0, $result['B0TESTASIN']['new_fcst']);
        $this->assertSame(150.0, $result['B0TESTASIN']['existing_sum']);
        $this->assertSame('', $result['B0TESTASIN']['notes']);
    }

    public function test_parse_skips_rows_with_no_real_asin(): void
    {
        $path = $this->buildFixture([
            ['SKU1', '', 0],
            ['SKU2', 'NA', 0],
        ]);

        $result = (new PoForecastXlsxParser)->parse($path);

        $this->assertSame([], $result);
    }

    /**
     * Regression for a second real production 500, hit immediately after
     * fixing the memory-exhaustion one below: with calculateFormulas
     * disabled, a formula cell PhpSpreadsheet can't resolve to a cached
     * value reads back as its own raw formula text. A garbage leftover
     * formula cell sitting in the ASIN column (confirmed in the same real
     * file that caused the memory crash) isn't a real ASIN and, unguarded,
     * 500s the insert outright — `po_import_forecast.asin` is varchar(20)
     * and a real ASIN is always exactly 10 characters, but the formula
     * string is much longer ("String data, right truncated" from MySQL
     * strict mode).
     */
    public function test_parse_skips_a_row_whose_asin_cell_is_an_unresolved_formula(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['SKU', 'ASIN', 'FCST', 'Wk1'], null, 'A1');
        $sheet->fromArray(['SKU1', 'B0TESTASIN', 307, 100], null, 'A2');
        // No cached value for this formula (never calculated before saving),
        // so it reads back as the raw formula text with calculateFormulas
        // disabled — the same shape (an unresolved formula landing in the
        // ASIN cell) as the real file's #REF! VLOOKUP, minus the whole-
        // column external-sheet reference already covered by the memory
        // test below (and which the Xlsx writer itself hangs on when that
        // referenced sheet doesn't exist in a fixture — not worth fighting
        // for what this test needs to prove).
        $sheet->setCellValue('B3', '=CONCATENATE("garbage-formula-not-a-real-asin")');
        $sheet->fromArray(['SKU2', null, 0], null, 'A3');

        $path = tempnam(sys_get_temp_dir(), 'fc_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        $result = (new PoForecastXlsxParser)->parse($path);

        $this->assertArrayHasKey('B0TESTASIN', $result);
        $this->assertCount(1, $result);
        foreach (array_keys($result) as $asin) {
            $this->assertLessThanOrEqual(20, strlen($asin));
        }
    }

    /**
     * Regression for a real production 500 (memory exhausted, ~256MB limit)
     * on a genuine staff forecast file: a leftover VLOOKUP formula against a
     * whole-column range on another sheet, combined with column-width
     * formatting stretched out to a huge column index — a common by-product
     * of "select all columns, format" in Excel. toArray()'s default
     * unbounded "A1:{highestColumn}{highestRow}" plus calculateFormulas
     * evaluating that formula's own huge range argument is what crashed;
     * confirmed live against the real file that triggered it. This fixture
     * reproduces both ingredients directly, at a much smaller (but still
     * clearly-beyond-real-data) scale so the test itself stays fast.
     */
    public function test_parse_survives_bloated_column_formatting_and_a_whole_column_formula_reference(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['SKU', 'ASIN', 'FCST', 'Wk1'], null, 'A1');
        $sheet->fromArray(['SKU1', 'B0TESTASIN', 307, 100], null, 'A2');

        // Formatting-only column, far past any real data — inflates
        // getHighestColumn() without adding any real content.
        $sheet->getColumnDimension('BZ')->setWidth(12);

        // A leftover formula referencing a whole-column range on another
        // sheet — the real crash's actual trigger once calculateFormulas
        // isn't disabled.
        $junk = $spreadsheet->createSheet();
        $junk->setTitle('rough work');
        $junk->fromArray(['x', 'y', 'z'], null, 'A1');
        $sheet->setCellValue('J50', "=IFERROR(VLOOKUP(A2,'rough work'!A:C,3,FALSE()),\"\")");

        $path = tempnam(sys_get_temp_dir(), 'fc_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        $result = (new PoForecastXlsxParser)->parse($path);

        $this->assertArrayHasKey('B0TESTASIN', $result);
        $this->assertSame(307.0, $result['B0TESTASIN']['new_fcst']);
        $this->assertSame(100.0, $result['B0TESTASIN']['existing_sum']);
    }

    public function test_exporter_appends_dated_and_total_columns(): void
    {
        $original = $this->buildFixture([
            ['SKU1', 'B0TESTASIN', 307, 100, 50, 0],
        ]);

        $csv = (new PoForecastXlsxExporter)->export($original, ['B0TESTASIN' => 40], '6/22/26');

        $path = tempnam(sys_get_temp_dir(), 'fc_out_').'.xlsx';
        file_put_contents($path, $csv);
        $rows = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);

        $this->assertSame('6/22/26', $rows[0][6]); // column G (index 6) = new dated column header
        $this->assertSame('Total Ordered This Month', $rows[0][7]);
        $this->assertSame(40, $rows[1][6]); // this PO's accepted units written under the dated column
        $this->assertSame(190.0, $rows[1][7]); // 100+50+0 existing + 40 new = 190
    }

    /**
     * Regression for a third real production failure, direct follow-up to
     * the memory-exhaustion parse() fix above: "Download Updated Forecast"
     * itself started timing out on the exact same real file once upload
     * started succeeding. Root cause was different from the read-side
     * fixes above — PhpSpreadsheet's Xlsx *writer* recalculates every
     * formula in the workbook before saving by default
     * (BaseWriter::$preCalculateFormulas), independent of
     * calculateFormulas on the reader side and independent of which cells
     * export() actually touches, so the same leftover whole-column VLOOKUP
     * hit again on save() this time. Confirmed live against the real file
     * before the fix (memory exhausted, same Coordinate.php crash site);
     * this fixture reproduces the same two-ingredient shape at test scale.
     */
    public function test_export_survives_bloated_column_formatting_and_a_whole_column_formula_reference(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['SKU', 'ASIN', 'FCST', 'Wk1'], null, 'A1');
        $sheet->fromArray(['SKU1', 'B0TESTASIN', 307, 100], null, 'A2');
        $sheet->getColumnDimension('BZ')->setWidth(12);
        $junk = $spreadsheet->createSheet();
        $junk->setTitle('rough work');
        $junk->fromArray(['x', 'y', 'z'], null, 'A1');
        $sheet->setCellValue('J50', "=IFERROR(VLOOKUP(A2,'rough work'!A:C,3,FALSE()),\"\")");

        $original = tempnam(sys_get_temp_dir(), 'fc_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($original);

        $csv = (new PoForecastXlsxExporter)->export($original, ['B0TESTASIN' => 40], '6/22/26');

        $path = tempnam(sys_get_temp_dir(), 'fc_out_').'.xlsx';
        file_put_contents($path, $csv);
        $rows = IOFactory::load($path)->getActiveSheet()->toArray(null, false, false, false);

        $this->assertSame('6/22/26', $rows[0][4]);
        $this->assertSame(40, $rows[1][4]);
        $this->assertSame(140.0, $rows[1][5]); // 100 existing + 40 new = 140
    }
}
