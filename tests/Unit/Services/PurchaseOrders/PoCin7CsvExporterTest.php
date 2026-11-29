<?php

namespace Tests\Unit\Services\PurchaseOrders;

use App\Models\PoImport;
use App\Models\PoImportLine;
use App\Models\WarehouseLocation;
use App\Services\PurchaseOrders\PoCin7CsvExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PoCin7CsvExporterTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_skips_lines_with_zero_accepted_qty(): void
    {
        WarehouseLocation::create([
            'code' => 'XYZ1', 'is_bulk' => false, 'company' => 'Acme', 'first_name' => 'A', 'last_name' => 'B',
            'address1' => '1 St', 'address2' => '', 'city' => 'City', 'province' => 'ON', 'postal_code' => 'A1A1A1', 'country' => 'CA',
        ]);
        $import = PoImport::create(['imported_at' => now(), 'original_filename' => 'f.xls', 'is_bulk' => false, 'xls_blob' => 'x']);
        PoImportLine::create([
            'import_id' => $import->id, 'line_index' => 0, 'po_number' => 'PO1', 'amazon_sku' => 'SKU-A',
            'ship_to_location' => 'Ship to XYZ1', 'requested_qty' => 10, 'accepted_qty' => 0, 'cost' => 1.5, 'is_caddy' => false,
        ]);
        PoImportLine::create([
            'import_id' => $import->id, 'line_index' => 1, 'po_number' => 'PO1', 'amazon_sku' => 'SKU-B',
            'ship_to_location' => 'Ship to XYZ1', 'requested_qty' => 5, 'accepted_qty' => 5, 'cost' => 2.0, 'is_caddy' => false,
        ]);

        $csv = (new PoCin7CsvExporter)->export($import->lines()->orderBy('line_index')->get(), false);

        $this->assertStringNotContainsString('SKU-A', $csv);
        $this->assertStringContainsString('SKU-B', $csv);
        $this->assertStringContainsString('Acme', $csv);
    }

    public function test_export_converts_caddy_lines_to_cases(): void
    {
        WarehouseLocation::create([
            'code' => 'XYZ1', 'is_bulk' => false, 'company' => 'Acme', 'first_name' => 'A', 'last_name' => 'B',
            'address1' => '1 St', 'address2' => '', 'city' => 'City', 'province' => 'ON', 'postal_code' => 'A1A1A1', 'country' => 'CA',
        ]);
        $import = PoImport::create(['imported_at' => now(), 'original_filename' => 'f.xls', 'is_bulk' => false, 'xls_blob' => 'x']);
        PoImportLine::create([
            'import_id' => $import->id, 'line_index' => 0, 'po_number' => 'PO1', 'amazon_sku' => 'SKU-CADDY',
            'ship_to_location' => 'Ship to XYZ1', 'requested_qty' => 12, 'accepted_qty' => 12, 'cost' => 3.0, 'is_caddy' => true,
        ]);

        $csv = (new PoCin7CsvExporter)->export($import->lines()->orderBy('line_index')->get(), false);
        $rows = array_map('str_getcsv', explode("\n", trim($csv)));

        // 12 eaches accepted / CADDY_SIZE(6) = 2 cases, price scaled up ×6.
        $this->assertSame('SKU-CADDY', $rows[1][14]);
        $this->assertEquals(2, $rows[1][15]);
        $this->assertEquals(18.0, (float) $rows[1][16]);
    }

    public function test_bulk_export_adds_etd_column_from_window_start(): void
    {
        $import = PoImport::create(['imported_at' => now(), 'original_filename' => 'f.xls', 'is_bulk' => true, 'xls_blob' => 'x']);
        PoImportLine::create([
            'import_id' => $import->id, 'line_index' => 0, 'po_number' => 'PO1', 'amazon_sku' => 'SKU-A',
            'ship_to_location' => 'Ship to XYZ1', 'window_start' => '2027-03-05', 'window_end' => '2027-03-11', 'requested_qty' => 10, 'accepted_qty' => 10, 'cost' => 1.0, 'is_caddy' => false,
        ]);

        $csv = (new PoCin7CsvExporter)->export($import->lines()->get(), true);

        $this->assertStringContainsString('ETD', $csv);
        $this->assertStringContainsString('5 Mar 2027 12:00 AM', $csv);
        $this->assertStringNotContainsString('11 Mar 2027', $csv);
    }

    /**
     * Regular (non-bulk) POs never had an ETD column at all until now —
     * added to match bulk-buy's own column, but sourced from window_end
     * (the last day the PO can still ship), not window_start like bulk —
     * a regular PO's window is a real multi-day range, unlike bulk-buy's
     * single pre-agreed ship date.
     */
    public function test_regular_export_adds_etd_column_from_window_end(): void
    {
        WarehouseLocation::create([
            'code' => 'XYZ1', 'is_bulk' => false, 'company' => 'Acme', 'first_name' => 'A', 'last_name' => 'B',
            'address1' => '1 St', 'address2' => '', 'city' => 'City', 'province' => 'ON', 'postal_code' => 'A1A1A1', 'country' => 'CA',
        ]);
        $import = PoImport::create(['imported_at' => now(), 'original_filename' => 'f.xls', 'is_bulk' => false, 'xls_blob' => 'x']);
        PoImportLine::create([
            'import_id' => $import->id, 'line_index' => 0, 'po_number' => 'PO1', 'amazon_sku' => 'SKU-A',
            'ship_to_location' => 'Ship to XYZ1', 'window_start' => '2027-03-05', 'window_end' => '2027-03-11', 'requested_qty' => 10, 'accepted_qty' => 10, 'cost' => 1.0, 'is_caddy' => false,
        ]);

        $csv = (new PoCin7CsvExporter)->export($import->lines()->get(), false);

        $this->assertStringContainsString('ETD', $csv);
        $this->assertStringContainsString('11 Mar 2027 12:00 AM', $csv);
        $this->assertStringNotContainsString('5 Mar 2027', $csv);
    }

    public function test_bulk_buy_contact_puts_the_location_code_in_the_first_name_to_match_cin7(): void
    {
        // Uses the real seeded Milton bulk-buy row, as migrated.
        $import = PoImport::create(['imported_at' => now(), 'original_filename' => 'f.xls', 'is_bulk' => true, 'xls_blob' => 'x']);
        PoImportLine::create([
            'import_id' => $import->id, 'line_index' => 0, 'po_number' => 'PO1', 'amazon_sku' => 'SKU-A',
            'ship_to_location' => 'XYY4 - Milton, ON', 'requested_qty' => 5, 'accepted_qty' => 5, 'cost' => 2.0, 'is_caddy' => false,
            'window_start' => '2026-11-10',
        ]);

        $csv = (new PoCin7CsvExporter)->export($import->lines()->get(), true);
        $rows = array_map('str_getcsv', explode("\n", trim($csv)));

        // Company / First / Last, then the same three as the delivery contact.
        $this->assertSame(['AMAZON - MILTON', 'BULK BUY - XYY4', 'Milton, ON'], array_slice($rows[1], 2, 3));
        $this->assertSame(['AMAZON - MILTON', 'BULK BUY - XYY4', 'Milton, ON'], array_slice($rows[1], 5, 3));
    }
}
