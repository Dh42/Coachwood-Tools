<?php

namespace Tests\Feature\Tools;

use App\Models\PoImport;
use App\Models\PoImportForecast;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PoCheckerOverForecastTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'po-checker')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    protected function fakePoUpload(): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $headers = ['PO', 'Product name', 'Model number', 'ASIN', 'Requested quantity', 'Ship-to location', 'Window start', 'Window end', 'External ID', 'Cost'];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray([['PO999', 'Widget', 'SKU-A', 'ASIN000001', 10, 'Ship to XYZ1', '01/Jan/2027', '05/Jan/2027', 'EXT1', 5.00]], null, 'A2');

        $path = tempnam(sys_get_temp_dir(), 'po_test_').'.xls';
        IOFactory::createWriter($spreadsheet, 'Xls')->save($path);

        return new UploadedFile($path, 'POItemExport.xls', 'application/vnd.ms-excel', null, true);
    }

    protected function fakeForecastUpload(float $newFcst): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['SKU', 'ASIN', 'FCST', 'Wk1'], null, 'A1');
        $sheet->fromArray([['SKU-A', 'ASIN000001', $newFcst, 0]], null, 'A2');

        $path = tempnam(sys_get_temp_dir(), 'fc_test_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        return new UploadedFile($path, 'forecast.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_uploading_with_a_forecast_file_persists_per_asin_comparison_rows(): void
    {
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.po-checker.upload'), [
            'po_file' => $this->fakePoUpload(),
            'forecast_file' => $this->fakeForecastUpload(5),
            'is_bulk' => '1',
        ]);

        $import = PoImport::firstOrFail();
        $this->assertNotNull($import->forecast_xls_blob);
        $this->assertSame('forecast.xlsx', $import->forecast_filename);

        $forecast = PoImportForecast::where('import_id', $import->id)->where('asin', 'ASIN000001')->firstOrFail();
        $this->assertEquals(5, $forecast->new_fcst);
    }

    public function test_review_page_shows_over_forecast_badge_when_accepted_exceeds_the_limit(): void
    {
        $user = $this->userWithAccess();

        // Bulk mode auto-accepts the full requested qty (10), well above
        // the forecast limit of 5 set below, so the badge should already
        // read "Over forecast" on first render — no extra edit needed.
        $this->actingAs($user)->post(route('tools.po-checker.upload'), [
            'po_file' => $this->fakePoUpload(),
            'forecast_file' => $this->fakeForecastUpload(5),
            'is_bulk' => '1',
        ]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->get(route('tools.po-checker.index', ['import' => $import->id]));

        $response->assertOk()->assertSee('Over forecast');
    }

    public function test_review_page_shows_forecast_ok_badge_when_within_the_limit(): void
    {
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.po-checker.upload'), [
            'po_file' => $this->fakePoUpload(),
            'forecast_file' => $this->fakeForecastUpload(500),
            'is_bulk' => '1',
        ]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->get(route('tools.po-checker.index', ['import' => $import->id]));

        $response->assertOk()->assertSee('Forecast OK');
    }

    public function test_export_updated_forecast_downloads_a_workbook_with_the_new_column(): void
    {
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.po-checker.upload'), [
            'po_file' => $this->fakePoUpload(),
            'forecast_file' => $this->fakeForecastUpload(500),
            'is_bulk' => '1',
        ]);
        $import = PoImport::firstOrFail();

        $response = $this->actingAs($user)->get(route('tools.po-checker.export.updated-forecast', $import));

        $response->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
    }

    public function test_export_updated_forecast_404s_when_no_forecast_file_was_uploaded(): void
    {
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.po-checker.upload'), ['po_file' => $this->fakePoUpload()]);
        $import = PoImport::firstOrFail();

        $this->actingAs($user)->get(route('tools.po-checker.export.updated-forecast', $import))->assertNotFound();
    }
}
