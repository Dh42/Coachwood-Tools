<?php

namespace Tests\Unit\Services\PriceMonitor;

use App\Services\PriceMonitor\VendorCentralCatalogImportParser;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class VendorCentralCatalogImportParserTest extends TestCase
{
    /**
     * Mirrors the real Vendor Central export's shape: row 1 carries a
     * `settings=` query string declaring labelRow/attributeRow/dataRow
     * (deliberately different per sheet here, to prove the parser reads
     * this per-sheet rather than assuming a fixed layout); row 3 = human
     * labels; row 4 = technical attribute keys (column order deliberately
     * different per sheet too — the parser must look these up by name, not
     * position); a requirement-level row and an example row sit between
     * the attribute row and where real data starts.
     */
    protected function buildFixture(): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        // Sheet 1: dataRow=7 (matches the real export), non-Template name mixed in to prove it's skipped.
        $sheet1 = $spreadsheet->createSheet();
        $sheet1->setTitle('Template-DRINK_FLAVORED');
        $sheet1->fromArray(['settings=feedType=5100&labelRow=3&attributeRow=4&dataRow=7&flavor=vendor'], null, 'A1');
        $sheet1->fromArray(['Vendor SKU', 'Product Type', 'Item Name', 'Merchant Suggested ASIN', 'List Price', 'Cost Price', 'Parentage Level', 'Brand', 'Flavor'], null, 'A3');
        $sheet1->fromArray(['vendor_sku#1.value', 'product_type#1.value', 'item_name#1.value', 'merchant_suggested_asin#1.value', 'list_price#1.value', 'cost_price#1.value', 'parentage_level#1.value', 'brand#1.value', 'flavor#1.value'], null, 'A4');
        $sheet1->fromArray(['REQUIRED', 'REQUIRED', 'REQUIRED', 'OPTIONAL', 'OPTIONAL', 'OPTIONAL', 'OPTIONAL', 'OPTIONAL', 'OPTIONAL'], null, 'A5');
        $sheet1->fromArray(['ABC123', 'DRINK_FLAVORED', 'Example Product', 'B0EXAMPLE1', 39.99, 24.00, '', 'BioSteel', 'Example'], null, 'A6'); // example row, must be skipped
        $sheet1->fromArray(['SKU-1', 'DRINK_FLAVORED', 'Real Product One', 'B0REAL0001', 39.99, 24.00, '', 'BioSteel', 'Grape'], null, 'A7');
        $sheet1->fromArray(['', 'DRINK_FLAVORED', 'Real Product With No SKU', 'B0REAL0002', 10.00, 5.00, '', 'BioSteel', 'Rainbow Twist'], null, 'A8'); // blank sku — kept, not skipped
        $sheet1->fromArray(['', 'DRINK_FLAVORED', 'A Variation Parent', 'B0REAL0004', null, null, 'Parent', 'BioSteel', ''], null, 'A9');

        $ignored = $spreadsheet->createSheet();
        $ignored->setTitle('Dropdown Lists');
        $ignored->fromArray(['this sheet should never be scanned']);

        // Sheet 2: a different attribute column order AND a different dataRow (10, not 7) — proves
        // columns are located by name (not position) and dataRow is read per sheet (not hardcoded).
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Template-NUTRITIONAL_SUPPLEMENT');
        $sheet2->fromArray(['settings=feedType=5100&labelRow=3&attributeRow=4&dataRow=10&flavor=vendor'], null, 'A1');
        $sheet2->fromArray(['Item Name', 'Merchant Suggested ASIN', 'Vendor SKU', 'Product Type'], null, 'A3');
        $sheet2->fromArray(['item_name#1.value', 'merchant_suggested_asin#1.value', 'vendor_sku#1.value', 'product_type#1.value'], null, 'A4');
        $sheet2->fromArray(['REQUIRED', 'OPTIONAL', 'REQUIRED', 'REQUIRED'], null, 'A5');
        $sheet2->fromArray(['Example', 'B0EXAMPLE2', 'XYZ', 'NUTRITIONAL_SUPPLEMENT'], null, 'A6');
        $sheet2->fromArray(['', '', '', ''], null, 'A7'); // between example and real data — must not be read as data
        $sheet2->fromArray(['', '', '', ''], null, 'A8');
        $sheet2->fromArray(['', '', '', ''], null, 'A9');
        $sheet2->fromArray(['Real Product Two', 'B0REAL0003', 'SKU-2', 'NUTRITIONAL_SUPPLEMENT'], null, 'A10');

        $path = tempnam(sys_get_temp_dir(), 'vc_import_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        return $path;
    }

    public function test_parses_real_rows_across_every_template_sheet_and_skips_the_example_row(): void
    {
        $rows = (new VendorCentralCatalogImportParser)->parse($this->buildFixture());
        $byAsin = collect($rows)->keyBy('asin');

        // B0REAL0001, B0REAL0002 (no sku — kept), B0REAL0004 (parent), B0REAL0003 — B0EXAMPLE* never real data.
        $this->assertCount(4, $rows);
        $this->assertFalse($byAsin->has('B0EXAMPLE1'));
        $this->assertFalse($byAsin->has('B0EXAMPLE2'));
    }

    public function test_a_row_with_no_sku_is_kept_not_dropped(): void
    {
        $rows = collect((new VendorCentralCatalogImportParser)->parse($this->buildFixture()))->keyBy('asin');

        $this->assertTrue($rows->has('B0REAL0002'));
        $this->assertNull($rows['B0REAL0002']['sku']);
    }

    public function test_parentage_level_parent_sets_is_parent(): void
    {
        $rows = collect((new VendorCentralCatalogImportParser)->parse($this->buildFixture()))->keyBy('asin');

        $this->assertTrue($rows['B0REAL0004']['is_parent']);
        $this->assertFalse($rows['B0REAL0001']['is_parent']);
    }

    public function test_brand_and_flavor_are_captured_as_is(): void
    {
        $rows = collect((new VendorCentralCatalogImportParser)->parse($this->buildFixture()))->keyBy('asin');

        $this->assertSame('BioSteel', $rows['B0REAL0001']['brand']);
        $this->assertSame('Grape', $rows['B0REAL0001']['flavor']);
    }

    public function test_a_blank_flavor_cell_is_null_not_an_empty_string(): void
    {
        $rows = collect((new VendorCentralCatalogImportParser)->parse($this->buildFixture()))->keyBy('asin');

        $this->assertNull($rows['B0REAL0004']['flavor']);
    }

    public function test_columns_are_located_by_attribute_name_not_position(): void
    {
        // Sheet 2 deliberately has a completely different column order from sheet 1.
        $rows = (new VendorCentralCatalogImportParser)->parse($this->buildFixture());
        $row = collect($rows)->firstWhere('asin', 'B0REAL0003');

        $this->assertNotNull($row);
        $this->assertSame('SKU-2', $row['sku']);
        $this->assertSame('Real Product Two', $row['title']);
        $this->assertSame('NUTRITIONAL_SUPPLEMENT', $row['product_type']);
    }

    public function test_data_row_is_read_per_sheet_not_hardcoded(): void
    {
        // Sheet 2 declares dataRow=10 (not 7) — real data one row later than sheet 1's own layout.
        $rows = (new VendorCentralCatalogImportParser)->parse($this->buildFixture());

        $this->assertTrue(collect($rows)->contains('asin', 'B0REAL0003'));
    }

    public function test_parses_price_fields_as_floats(): void
    {
        $rows = (new VendorCentralCatalogImportParser)->parse($this->buildFixture());
        $row = collect($rows)->firstWhere('asin', 'B0REAL0001');

        $this->assertSame(39.99, $row['list_price']);
        $this->assertSame(24.0, $row['cost']);
    }

    public function test_type_cell_is_normalized_to_amazons_upper_snake_case(): void
    {
        // A hand-edited/corrupted export can carry a stray-space or lowercase
        // product_type cell — normalizing here stops that from silently
        // becoming a products.type value Amazon's own API will 404 on.
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Template-PROTEIN_POWDER');
        $sheet->fromArray(['settings=feedType=5100&labelRow=3&attributeRow=4&dataRow=7&flavor=vendor'], null, 'A1');
        $sheet->fromArray(['Vendor SKU', 'Product Type', 'Item Name', 'Merchant Suggested ASIN'], null, 'A3');
        $sheet->fromArray(['vendor_sku#1.value', 'product_type#1.value', 'item_name#1.value', 'merchant_suggested_asin#1.value'], null, 'A4');
        $sheet->fromArray(['REQUIRED', 'REQUIRED', 'REQUIRED', 'OPTIONAL'], null, 'A5');
        $sheet->fromArray(['EXAMPLE', 'protein supplement powder', 'Example Product', 'B0EXAMPLE9'], null, 'A6');
        $sheet->fromArray(['SKU-9', ' protein supplement powder ', 'Real Product Nine', 'B0REAL0009'], null, 'A7');

        $path = tempnam(sys_get_temp_dir(), 'vc_import_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        $rows = (new VendorCentralCatalogImportParser)->parse($path);
        $row = collect($rows)->firstWhere('asin', 'B0REAL0009');

        $this->assertNotNull($row);
        $this->assertSame('PROTEIN_SUPPLEMENT_POWDER', $row['product_type']);
    }

    /**
     * Real, live-found source-file bug (2026-09-21): a numeric-looking
     * vendor_sku value comes back from a real Vendor Central export with
     * floating-point noise already baked into the cell's own string value
     * — confirmed the cell's declared type is 's' (string), not numeric.
     */
    public function test_a_float_corrupted_numeric_sku_is_rounded_to_two_decimals(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Template-NUTRITIONAL_SUPPLEMENT');
        $sheet->fromArray(['settings=feedType=5100&labelRow=3&attributeRow=4&dataRow=7&flavor=vendor'], null, 'A1');
        $sheet->fromArray(['Vendor SKU', 'Product Type', 'Item Name', 'Merchant Suggested ASIN'], null, 'A3');
        $sheet->fromArray(['vendor_sku#1.value', 'product_type#1.value', 'item_name#1.value', 'merchant_suggested_asin#1.value'], null, 'A4');
        $sheet->fromArray(['REQUIRED', 'REQUIRED', 'REQUIRED', 'OPTIONAL'], null, 'A5');
        $sheet->fromArray(['EXAMPLE', 'NUTRITIONAL_SUPPLEMENT', 'Example', 'B0EXAMPLE8'], null, 'A6');
        $sheet->setCellValue('A7', '6001030.0099999998');
        $sheet->setCellValueExplicit('A7', '6001030.0099999998', DataType::TYPE_STRING);
        $sheet->fromArray(['NUTRITIONAL_SUPPLEMENT', 'Corrupted Numeric SKU', 'B0REAL0010'], null, 'B7');

        $path = tempnam(sys_get_temp_dir(), 'vc_import_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        $rows = collect((new VendorCentralCatalogImportParser)->parse($path))->keyBy('asin');

        $this->assertSame('6001030.01', $rows['B0REAL0010']['sku']);
    }

    public function test_a_genuine_alphanumeric_sku_is_never_touched_by_the_numeric_normalizer(): void
    {
        $rows = collect((new VendorCentralCatalogImportParser)->parse($this->buildFixture()))->keyBy('asin');

        $this->assertSame('SKU-1', $rows['B0REAL0001']['sku']);
    }
}
