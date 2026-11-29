<?php

namespace Tests\Unit\Services\PriceMonitor;

use App\Cutover\Cutover;
use App\Models\Product;
use App\Services\PriceMonitor\MrpCogsImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class MrpCogsImporterTest extends TestCase
{
    use RefreshDatabase;

    /** Same layout as the real "Mix - MRP.xlsx": rate label in M1/value in O1, headers on row 3, Total COGS in S. */
    private function workbook(array $rows, float $rate = 0.7): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('Other sheet');
        $sheet = $spreadsheet->createSheet()->setTitle(MrpCogsImporter::SHEET);
        $sheet->setCellValue('A1', 'FG Inventory Pipeline');
        $sheet->setCellValue('M1', 'Exchange Rate:');
        $sheet->setCellValue('O1', $rate);
        $sheet->setCellValue('A3', 'FG SKU');
        $sheet->setCellValue('M3', 'Product Cost (USD)');
        $sheet->setCellValue('S3', 'Total COGS (USD)');
        foreach ($rows as $i => [$sku, $total]) {
            $sheet->setCellValue('A'.($i + 4), $sku);
            $sheet->setCellValue('S'.($i + 4), $total);
        }

        $path = tempnam(sys_get_temp_dir(), 'mrp_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        return $path;
    }

    public function test_averages_a_skus_rows_and_converts_usd_to_cad_at_the_sheets_rate(): void
    {
        $path = $this->workbook([
            ['001-140BR', 2.8], ['001-140BR', 6.3], ['001-140BR', 0], ['001-140BR', null],
            ['001-140LL', '=M5+2.1'], // formula: read from Excel's cached result
        ]);

        $parsed = (new MrpCogsImporter)->parse($path);

        $this->assertSame(0.7, $parsed['rate']);
        // (2.8 + 6.3) / 2 = 4.55 USD; zero and blank rows ignored; ÷ 0.7 = 6.50 CAD.
        $this->assertSame(['cogs_cad' => 6.5, 'rows' => 2], $parsed['by_sku']['001-140BR']);
        $this->assertSame(3.0, $parsed['by_sku']['001-140LL']['cogs_cad']);
    }

    public function test_matches_exact_skus_case_insensitively_and_by_the_confirmed_overrides(): void
    {
        Product::factory()->create(['asin' => 'B0EXACT001', 'sku' => '060-ac', 'cost' => 23.99]);
        Product::factory()->create(['asin' => 'B07GRFC5MM', 'sku' => '001-700.01', 'cost' => 60]); // override → 001-700MB
        Product::factory()->create(['asin' => 'B0NOMATCH1', 'sku' => 'RTD-BC-12', 'cost' => 24, 'cogs' => 7.5]);

        $result = (new MrpCogsImporter)->match([
            '060-AC' => ['cogs_cad' => 6.43, 'rows' => 2],
            '001-700MB' => ['cogs_cad' => 18.58, 'rows' => 3],
        ]);

        $bySku = collect($result['matched'])->mapWithKeys(fn ($m) => [$m['product']->asin => [$m['fg_sku'], $m['new']]]);
        $this->assertSame(['060-AC', 6.43], $bySku['B0EXACT001']);
        $this->assertSame(['001-700MB', 18.58], $bySku['B07GRFC5MM']);
        $this->assertSame(['B0NOMATCH1'], array_map(fn ($p) => $p->asin, $result['unmatched']));
    }

    public function test_command_saves_matched_cogs_leaves_others_alone_and_never_touches_amazons_cost(): void
    {
        $matched = Product::factory()->create(['asin' => 'B0EXACT001', 'sku' => '001-140BR', 'cost' => 20]);
        $other = Product::factory()->create(['asin' => 'B0NOMATCH1', 'sku' => 'RTD-BC-12', 'cost' => 24, 'cogs' => 7.5]);
        $path = $this->workbook([['001-140BR', 2.8], ['001-140BR', 6.3]]);

        $this->artisan('products:import-mrp-cogs', ['file' => $path, '--dry-run' => true])->assertSuccessful();
        $this->assertNull($matched->fresh()->cogs);

        // Saving waits until this app owns the products (decision 2026-11-29).
        Cutover::markMoved('products');
        $this->artisan('products:import-mrp-cogs', ['file' => $path])->assertSuccessful();
        $this->assertSame('6.50', $matched->fresh()->cogs);
        $this->assertSame('20.00', $matched->fresh()->cost);
        $this->assertSame('7.50', $other->fresh()->cogs);
    }
}
