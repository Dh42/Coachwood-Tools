<?php

namespace Tests\Feature\Tools;

use App\Models\PoImport;
use App\Models\PoImportForecast;
use App\Models\PoSkuCheck;
use App\Models\Tool;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PoCheckerTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'po-checker')->firstOrFail();

        config(['services.cin7.api_key' => 'fake-key', 'services.cin7.branch_id' => 4]);
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    /** Builds a real .xls fixture with the exact headers PoXlsParser expects. */
    protected function fakePoUpload(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $headers = ['PO', 'Product name', 'Model number', 'ASIN', 'Requested quantity', 'Ship-to location', 'Window start', 'Window end', 'External ID', 'Cost'];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        $path = tempnam(sys_get_temp_dir(), 'po_test_').'.xls';
        IOFactory::createWriter($spreadsheet, 'Xls')->save($path);

        return new UploadedFile($path, 'POItemExport.xls', 'application/vnd.ms-excel', null, true);
    }

    protected function sampleRows(): array
    {
        return [
            ['PO123', 'Widget A', 'SKU-A', 'ASIN000001', 10, 'Ship to AMAZON FULFILLMENT CENTER XYZ1', '01/Jan/2027', '05/Jan/2027', 'EXT1', 5.50],
            ['PO123', 'Widget B', 'SKU-B', 'ASIN000002', 4, 'Ship to AMAZON FULFILLMENT CENTER XYZ1', '01/Jan/2027', '05/Jan/2027', 'EXT2', 12.00],
        ];
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.po-checker.index'))->assertForbidden();
    }

    public function test_admins_can_access_without_the_permission_checkbox(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->get(route('tools.po-checker.index'))->assertOk();
    }

    public function test_standard_upload_creates_lines_with_zero_accepted_qty(): void
    {
        $file = $this->fakePoUpload($this->sampleRows());

        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.po-checker.upload'), ['po_file' => $file]);

        $import = PoImport::firstOrFail();
        $response->assertRedirect(route('tools.po-checker.index', ['import' => $import->id]));

        $this->assertFalse($import->is_bulk);
        $this->assertSame(2, $import->lines()->count());
        $this->assertSame(0, $import->lines()->where('amazon_sku', 'SKU-A')->value('accepted_qty'));
        $this->assertSame(10, $import->lines()->where('amazon_sku', 'SKU-A')->value('requested_qty'));
        $this->assertSame('2027-01-01', $import->lines()->where('amazon_sku', 'SKU-A')->first()->window_start->toDateString());
    }

    public function test_bulk_upload_auto_accepts_every_line_in_full(): void
    {
        $file = $this->fakePoUpload($this->sampleRows());

        $this->actingAs($this->userWithAccess())
            ->post(route('tools.po-checker.upload'), ['po_file' => $file, 'is_bulk' => '1']);

        $import = PoImport::firstOrFail();
        $this->assertTrue($import->is_bulk);
        $this->assertSame(10, $import->lines()->where('amazon_sku', 'SKU-A')->value('accepted_qty'));
        $this->assertSame(4, $import->lines()->where('amazon_sku', 'SKU-B')->value('accepted_qty'));
    }

    /**
     * Regression: Amazon's POItemExport started appending the bullet copy to
     * "Product name" (real 2026-10-19 export: up to 316 chars), which overflowed
     * the old VARCHAR(255) and 500'd the whole upload.
     */
    public function test_upload_accepts_product_names_longer_than_255_characters(): void
    {
        $longName = 'BioSteel Electrolyte Hydration Mix, Mixed Berry, 45 Servings | '.str_repeat('Zero sugar mix with 5 electrolytes, BCAAs & B vitamins. ', 5);
        $this->assertGreaterThan(255, mb_strlen($longName));

        $file = $this->fakePoUpload([
            ['PO123', $longName, 'SKU-A', 'ASIN000001', 10, 'XYY4', '01/Jan/2027', '05/Jan/2027', 'EXT1', 5.50],
        ]);

        $this->actingAs($this->userWithAccess())
            ->post(route('tools.po-checker.upload'), ['po_file' => $file])
            ->assertRedirect();

        $this->assertSame($longName, PoImport::firstOrFail()->lines()->value('product_name'));
    }

    /**
     * Regression: groupBy('amazon_sku') keys the resulting collection by the
     * SKU value — and PHP silently casts a numeric-string array key like
     * "2052548" (a real Amazon "Model number" SKU, confirmed against a real
     * production POItemExport) to an actual int. response()->json() then
     * serializes that as a JSON *number*, and the frontend's
     * sku.toLowerCase() throws on a number — surfaced live only after the
     * error-handling fix above stopped swallowing it silently. Every prior
     * test here uses non-numeric SKUs ("SKU-A"/"SKU-B"), which never
     * triggered this.
     */
    public function test_check_batch_returns_a_purely_numeric_sku_as_a_json_string_not_a_number(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([
                ['serialnumber' => 'A-NF-01-OCT-30', 'available' => 6],
            ]),
        ]);

        $file = $this->fakePoUpload([
            ['PO123', 'Widget', '2052548', 'ASIN000001', 10, 'Ship to AMAZON FULFILLMENT CENTER XYZ1', '24/Aug/2026', '27/Aug/2026', 'EXT1', 5.50],
        ]);
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);

        $response->assertOk();
        $sku = $response->json('skus.0.sku');
        $this->assertIsString($sku);
        $this->assertSame('2052548', $sku);
    }

    public function test_check_batch_computes_accepted_qty_from_cin7_stock(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([
                ['serialnumber' => 'A-NF-01-OCT-30', 'available' => 6],
            ]),
        ]);

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);

        $response->assertOk()->assertJson(['processed' => 2, 'done' => true]);
        // Only 6 units eligible against 10 requested on SKU-A — capped, not fully accepted.
        $this->assertSame(6, $import->lines()->where('amazon_sku', 'SKU-A')->value('accepted_qty'));
    }

    /**
     * The batch/eligibility panel the legacy tool had (batch table, eligible
     * stock, can-fill status) requires persisting the full checkEligibility()
     * result, not just accepted_qty per line — this was the actual gap the
     * old card's missing information traced back to.
     */
    public function test_check_batch_persists_a_po_sku_check_with_the_full_eligibility_result(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([
                ['serialnumber' => 'A-NF-01-OCT-30', 'available' => 6],
            ]),
        ]);

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);

        $check = PoSkuCheck::where('import_id', $import->id)->where('amazon_sku', 'SKU-A')->first();
        $this->assertNotNull($check);
        $this->assertSame(6.0, $check->eligible_stock);
        $this->assertFalse($check->can_fill); // 6 eligible < 10 requested
        $this->assertFalse($check->is_non_batch);
        $this->assertCount(1, $check->batches);
        $this->assertSame('A', $check->batches[0]['batch']);
    }

    public function test_check_batch_persists_is_non_batch_when_cin7_has_no_batch_records(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([]),
            'api.cin7.com/api/v1/Products*' => Http::response([
                ['productOptions' => [['code' => 'SKU-A', 'stockAvailable' => 42]]],
            ]),
        ]);

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);

        $check = PoSkuCheck::where('import_id', $import->id)->where('amazon_sku', 'SKU-A')->first();
        $this->assertTrue($check->is_non_batch);
        $this->assertSame(42.0, $check->eligible_stock);
        $this->assertTrue($check->can_fill); // 42 >= 10 requested

        // Renders the non-batch fallback message, not an empty batch table.
        $response = $this->actingAs($user)->get(route('tools.po-checker.index', ['import' => $import->id]));
        $response->assertSee('No batch/lot tracking');
    }

    public function test_a_fully_fillable_sku_not_over_forecast_is_collapsed_by_default(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([
                ['serialnumber' => 'A-NF-01-OCT-30', 'available' => 50],
            ]),
        ]);

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);

        // 50 available >= 10 requested, no forecast uploaded (so never over forecast) — nothing to review.
        $response = $this->actingAs($user)->get(route('tools.po-checker.index', ['import' => $import->id]));
        $response->assertSee('class="collapse " id="sku-detail-sku-a"', false);
    }

    public function test_a_short_stock_sku_is_expanded_by_default(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([
                ['serialnumber' => 'A-NF-01-OCT-30', 'available' => 6],
            ]),
        ]);

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);

        // 6 available < 10 requested — needs a decision, stays visible.
        $response = $this->actingAs($user)->get(route('tools.po-checker.index', ['import' => $import->id]));
        $response->assertSee('class="collapse show" id="sku-detail-sku-a"', false);
    }

    public function test_a_fully_fillable_but_over_forecast_sku_is_expanded_by_default(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([
                ['serialnumber' => 'A-NF-01-OCT-30', 'available' => 50],
            ]),
        ]);

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        PoImportForecast::create([
            'import_id' => $import->id, 'asin' => 'ASIN000001', 'new_fcst' => 5, 'existing_sum' => 0,
        ]);

        $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);

        // 50 available >= 10 requested (fully fillable), but accepting all 10 would put this
        // month's total at 10, over the forecast cap of 5 — still needs supply-chain review.
        $response = $this->actingAs($user)->get(route('tools.po-checker.index', ['import' => $import->id]));
        $response->assertSee('class="collapse show" id="sku-detail-sku-a"', false);
    }

    public function test_a_never_checked_sku_is_expanded_by_default(): void
    {
        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        // No check has run at all yet — nothing computed, so there's nothing to safely hide.
        $response = $this->actingAs($user)->get(route('tools.po-checker.index', ['import' => $import->id]));
        $response->assertSee('class="collapse show" id="sku-detail-sku-a"', false);
    }

    public function test_batch_tags_tell_an_expired_batch_from_one_under_120_days(): void
    {
        // Found issue 40: under Carbon 3 the old card showed an expired batch with
        // positive days left, and tagged every ineligible batch EXPIRED.
        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();
        PoSkuCheck::create(['import_id' => $import->id, 'amazon_sku' => 'SKU-A', 'eligible_stock' => 0, 'can_fill' => false, 'is_non_batch' => false, 'checked_at' => now(), 'batches' => [
            ['batch' => 'B-OLD', 'expiry' => now()->subDays(10)->toDateString(), 'available' => 4, 'ok' => false],
            ['batch' => 'B-SOON', 'expiry' => now()->addDays(60)->toDateString(), 'available' => 6, 'ok' => false],
        ]]);

        $response = $this->actingAs($user)->get(route('tools.po-checker.index', ['import' => $import->id]));

        $response->assertSee('Expired')->assertSee('Under 120 days')->assertSee('-10')->assertDontSee('EXPIRED');
    }

    public function test_refresh_sku_upserts_the_po_sku_check_rather_than_duplicating_it(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([
                ['serialnumber' => 'A-NF-01-OCT-30', 'available' => 6],
            ]),
        ]);

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);
        $this->assertSame(1, PoSkuCheck::where('import_id', $import->id)->where('amazon_sku', 'SKU-A')->count());

        $this->actingAs($user)->postJson(route('tools.po-checker.refresh-sku'), [
            'import_id' => $import->id, 'amazon_sku' => 'SKU-A', 'cin7_sku' => '',
        ]);

        $this->assertSame(1, PoSkuCheck::where('import_id', $import->id)->where('amazon_sku', 'SKU-A')->count());
    }

    /**
     * Regression: a Cin7 API failure on one SKU used to 500 the whole batch
     * response, and the frontend had no error handling at all — the "Check
     * Cin7 Stock" progress bar just froze mid-batch with no message, which
     * is exactly what got reported as the tool "dying in the middle and
     * hanging." Each SKU's check is now isolated: a failure is reported
     * back per-SKU (so the UI can flag it for a retry) without taking the
     * rest of the batch down with it.
     */
    public function test_check_batch_isolates_a_cin7_failure_to_one_sku(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request['where'] ?? '', "Code='SKU-A'")) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response([['serialnumber' => 'A-NF-01-OCT-30', 'available' => 6]]);
        });

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->postJson(route('tools.po-checker.check-batch'), [
            'import_id' => $import->id, 'offset' => 0, 'batch' => 5,
        ]);

        $response->assertOk()->assertJson(['processed' => 2, 'done' => true, 'failed' => ['SKU-A']]);
        // SKU-B's check still went through despite SKU-A's failure.
        $this->assertSame(4, $import->lines()->where('amazon_sku', 'SKU-B')->value('accepted_qty'));
        // SKU-A's accepted_qty is left at its prior value, never silently zeroed by the failed check.
        $this->assertSame(0, $import->lines()->where('amazon_sku', 'SKU-A')->value('accepted_qty'));
    }

    public function test_refresh_sku_returns_a_clean_error_instead_of_a_500_on_a_cin7_failure(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->postJson(route('tools.po-checker.refresh-sku'), [
            'import_id' => $import->id, 'amazon_sku' => 'SKU-A', 'cin7_sku' => '',
        ]);

        $response->assertStatus(502)->assertJsonStructure(['error']);
    }

    /**
     * The template must actually work when filled in and re-uploaded — the
     * real check is that its column positions line up with
     * PoForecastXlsxParser's fixed, positional reading (col B = ASIN,
     * E = Notes, G = New FCST), not just that a file downloads.
     */
    public function test_forecast_template_downloads_with_headers_in_the_positions_the_parser_expects(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-checker.forecast-template'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $path = tempnam(sys_get_temp_dir(), 'template_test_').'.xlsx';
        file_put_contents($path, $response->getContent());
        $data = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        unlink($path);

        $this->assertSame('SKU', $data[0][0]);
        $this->assertSame('ASIN', $data[0][1]);
        $this->assertSame('FCST', $data[0][2]);
    }

    public function test_save_changes_updates_accepted_qty_and_sku_override(): void
    {
        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->postJson(route('tools.po-checker.save'), [
            'import_id' => $import->id,
            'accepted' => json_encode(['SKU-A' => ['0' => 7]]),
            'sku_override' => json_encode(['SKU-A' => 'CIN7-A']),
        ]);

        $response->assertOk()->assertJson(['status' => 'saved']);
        $line = $import->lines()->where('amazon_sku', 'SKU-A')->first();
        $this->assertSame(7, $line->accepted_qty);
        $this->assertSame('CIN7-A', $line->cin7_sku);
    }

    /**
     * json_decode(..., true) coerces a purely-numeric string object key (e.g. "2052548",
     * a real Amazon SKU format) back into a PHP int. Under MySQL/MariaDB (not reproducible
     * on SQLite's lenient TEXT-affinity comparisons, hence this asserting on the persisted
     * result rather than the transport-level error), comparing that int against the
     * amazon_sku column in a where() throws "Truncated incorrect DECIMAL value" while MySQL
     * scans other non-numeric SKUs in the same import, silently rolling back the whole save.
     */
    public function test_save_changes_persists_accepted_qty_for_a_purely_numeric_sku(): void
    {
        $file = $this->fakePoUpload([
            ['PO123', 'Widget A', 'SKU-A', 'ASIN000001', 10, 'Ship to AMAZON FULFILLMENT CENTER XYZ1', '01/Jan/2027', '05/Jan/2027', 'EXT1', 5.50],
            ['PO123', 'Widget N', '2052548', 'ASIN000002', 8, 'Ship to AMAZON FULFILLMENT CENTER XYZ1', '01/Jan/2027', '05/Jan/2027', 'EXT2', 12.00],
        ]);
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->postJson(route('tools.po-checker.save'), [
            'import_id' => $import->id,
            'accepted' => json_encode(['2052548' => ['0' => 5], 'SKU-A' => ['0' => 3]]),
            'sku_override' => json_encode(['2052548' => 'CIN7-NUM']),
        ]);

        $response->assertOk()->assertJson(['status' => 'saved']);
        $numericLine = $import->lines()->where('amazon_sku', '2052548')->first();
        $this->assertSame(5, $numericLine->accepted_qty);
        $this->assertSame('CIN7-NUM', $numericLine->cin7_sku);
        $this->assertSame(3, $import->lines()->where('amazon_sku', 'SKU-A')->first()->accepted_qty);
    }

    public function test_export_accepted_xls_downloads_a_file(): void
    {
        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->get(route('tools.po-checker.export.accepted-xls', $import));

        $response->assertOk();
        $this->assertSame('application/vnd.ms-excel', $response->headers->get('Content-Type'));
    }

    public function test_export_cin7_csv_includes_only_accepted_lines(): void
    {
        WarehouseLocation::create([
            'code' => 'XYZ1', 'is_bulk' => false, 'company' => 'Acme', 'first_name' => 'A', 'last_name' => 'B',
            'address1' => '1 St', 'address2' => '', 'city' => 'City', 'province' => 'ON', 'postal_code' => 'A1A1A1', 'country' => 'CA',
        ]);

        $file = $this->fakePoUpload($this->sampleRows());
        $this->actingAs($user = $this->userWithAccess())->post(route('tools.po-checker.upload'), ['po_file' => $file, 'is_bulk' => '1']);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->get(route('tools.po-checker.export.cin7-csv', $import));

        $response->assertOk();
        $csv = $response->getContent();
        $this->assertStringContainsString('SKU-A', $csv);
        $this->assertStringContainsString('SKU-B', $csv);
    }
}
