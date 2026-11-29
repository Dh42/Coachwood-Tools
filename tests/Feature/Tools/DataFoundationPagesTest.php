<?php

namespace Tests\Feature\Tools;

use App\Amazon\Catalog\CatalogReconciliation;
use App\Amazon\Ingestion\Fetcher;
use App\Amazon\Ingestion\FetchResult;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeFetcher;
use Tests\TestCase;

/**
 * Data Reliability and Catalog Reconciliation (Phase 1 plan), with
 * catalog:refresh and unit specs. Every value is made up.
 */
class DataFoundationPagesTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'B0MADEUP01';

    private const B = 'B0MADEUP02';

    private const C = 'B0MADEUP03';

    private FakeFetcher $amazon;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 12:00:00');
        Storage::fake('local');
        $this->amazon = new FakeFetcher;
        $this->app->instance(Fetcher::class, $this->amazon);
    }

    private function viewer(string ...$tools): User
    {
        $user = User::factory()->create()->assignRole('user');
        foreach ($tools as $tool) {
            $user->givePermissionTo("tool.{$tool}");
        }

        return $user;
    }

    private function admin(): User
    {
        return User::factory()->create()->assignRole('admin');
    }

    private function salesFor(array $asins, int $units = 60): string
    {
        $rows = [];
        foreach (range(5, 17) as $d) {
            foreach ($asins as $asin) {
                $rows[] = ['date' => sprintf('2026-11-%02d', $d), 'asin' => $asin, 'units' => $units];
            }
        }

        return FakeFetcher::sales($rows);
    }

    public function test_both_pages_need_their_permission_and_show_empty_states(): void
    {
        $this->actingAs($this->viewer())->get('/tools/data-reliability')->assertForbidden();
        $this->actingAs($this->viewer())->get('/tools/catalog-reconciliation')->assertForbidden();

        $this->actingAs($this->viewer('data-reliability'))->get('/tools/data-reliability')->assertOk()
            ->assertSee('Not pulled yet')->assertSee('Nothing quarantined')->assertSee('No failed requests');
        $this->actingAs($this->viewer('catalog-reconciliation'))->get('/tools/catalog-reconciliation')->assertOk()->assertSee('No ASINs yet');
    }

    public function test_data_reliability_shows_feeds_failures_quarantine_and_restatements(): void
    {
        $this->amazon->push(
            FetchResult::ok($this->salesFor([self::A])),
            FetchResult::ok($this->salesFor([self::A], 150)),
            FetchResult::failed('fatal', 'Report ended FATAL.'),
        );
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertFailed();
        $this->artisan('amazon:ingest', ['source' => 'vendor-inventory-daily'])->assertFailed();

        $page = $this->actingAs($this->viewer('data-reliability'))->get('/tools/data-reliability')->assertOk();
        $page->assertSee('Daily sales')->assertSee('On time')->assertSee('Units changed 150.0%')->assertSee('Report ended FATAL.');
        $page->assertDontSee('data-modal-open="release-', false);

        $admin = $this->actingAs($this->admin())->get('/tools/data-reliability')->assertOk();
        $admin->assertSee('data-modal-open="release-', false);
    }

    public function test_an_admin_can_publish_a_quarantined_period_and_others_cannot(): void
    {
        $this->amazon->push(FetchResult::ok($this->salesFor([self::A])), FetchResult::ok($this->salesFor([self::A], 150)));
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertFailed();
        $id = DB::table('amazon_ingestion_coverage')->where('status', 'quarantined')->orderBy('id')->value('id');

        $this->actingAs($this->viewer('data-reliability'))->post("/tools/data-reliability/coverage/{$id}/release")->assertForbidden();

        $this->actingAs($this->admin())->from('/tools/data-reliability')->post("/tools/data-reliability/coverage/{$id}/release")->assertRedirect('/tools/data-reliability');
        $this->assertNotSame('quarantined', DB::table('amazon_ingestion_coverage')->find($id)->status);
        $this->assertSame(1, DB::table('activity_log')->where('description', 'Released a quarantined Amazon data period')->count());
    }

    public function test_catalog_refresh_records_every_asin_and_the_page_flags_the_gaps(): void
    {
        $dim = DB::table('product_group_dimensions')->insertGetId(['slug' => 'product-line', 'name' => 'Product Line']);
        $group = DB::table('product_groups')->insertGetId(['dimension_id' => $dim, 'slug' => 'hydration', 'name' => 'Made-up Hydration']);
        DB::table('product_group_members')->insert(['group_id' => $group, 'asin' => self::A, 'assigned_by' => 'seed']);
        Product::create(['asin' => self::A, 'sku' => 'SKU-A', 'title' => 'Made-up Hydration Mix', 'type' => 'X', 'cost' => 10, 'cogs' => 8, 'active' => true]);
        Product::create(['asin' => self::B, 'sku' => null, 'title' => 'Made-up Bar', 'type' => 'X', 'cost' => null, 'active' => true]);

        // Sales for A and C (C is in no product list); a forecast for A and C.
        $this->amazon->push(FetchResult::ok($this->salesFor([self::A, self::C])));
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $this->amazon->push(FetchResult::ok(json_encode(['forecastByAsin' => [
            ['forecastGenerationDate' => '2026-11-15', 'asin' => self::A, 'startDate' => '2026-11-22', 'endDate' => '2026-11-28', 'meanForecastUnits' => 5, 'p70ForecastUnits' => 6, 'p80ForecastUnits' => 7, 'p90ForecastUnits' => 8],
            ['forecastGenerationDate' => '2026-11-15', 'asin' => self::C, 'startDate' => '2026-11-22', 'endDate' => '2026-11-28', 'meanForecastUnits' => 5, 'p70ForecastUnits' => 6, 'p80ForecastUnits' => 7, 'p90ForecastUnits' => 8],
        ]])));
        $this->artisan('amazon:ingest', ['source' => 'amazon-forecast'])->assertSuccessful();

        $this->artisan('catalog:refresh')->expectsOutputToContain('3 ASIN(s), 3 new; 1 not in products.')->assertSuccessful();

        $c = DB::table('catalog_asins')->where('asin', self::C)->sole();
        $this->assertSame('untracked', $c->lifecycle_status);
        $this->assertSame(['sales', 'forecast'], array_keys(json_decode($c->sources_json, true)));
        $this->assertSame('2026-11-05', substr((string) $c->first_seen_at, 0, 10));

        $rows = app(CatalogReconciliation::class)->rows()->keyBy('asin');
        $this->assertSame(['missing_unit_spec'], $rows[self::A]->flags);
        $this->assertEqualsCanonicalizing(['active_no_forecast', 'missing_unit_spec', 'missing_family', 'missing_cost'], $rows[self::B]->flags);
        $this->assertEqualsCanonicalizing(['forecast_not_tracked', 'selling_not_in_catalog'], $rows[self::C]->flags);
        $this->assertSame(780, $rows[self::A]->units_90d);

        $page = $this->actingAs($this->viewer('catalog-reconciliation'))->get('/tools/catalog-reconciliation?flag=selling_not_in_catalog')->assertOk();
        $page->assertSee(self::C)->assertDontSee('Made-up Hydration Mix')->assertSee('Not tracked');
        $this->actingAs($this->viewer('catalog-reconciliation'))->get('/tools/catalog-reconciliation')->assertOk()->assertSee('Made-up Hydration')->assertSee('All 3 ASINs');
    }

    public function test_a_unit_spec_is_suggested_saved_and_versioned(): void
    {
        $viewer = $this->viewer('catalog-reconciliation');
        Product::create(['asin' => self::A, 'sku' => 'SKU-A', 'title' => 'Made-up Hydration Mix', 'type' => 'X', 'active' => true]);
        $dim = DB::table('product_group_dimensions')->insertGetId(['slug' => 'format', 'name' => 'Format']);
        $flavourDim = DB::table('product_group_dimensions')->insertGetId(['slug' => 'flavour', 'name' => 'Flavour']);
        DB::table('product_group_members')->insert([
            ['group_id' => DB::table('product_groups')->insertGetId(['dimension_id' => $dim, 'slug' => 'stick-packs', 'name' => 'Stick Packs']), 'asin' => self::A, 'assigned_by' => 'seed'],
            ['group_id' => DB::table('product_groups')->insertGetId(['dimension_id' => $flavourDim, 'slug' => 'lemon', 'name' => 'Made-up Lemon']), 'asin' => self::A, 'assigned_by' => 'seed'],
        ]);

        $this->actingAs($viewer)->get('/tools/catalog-reconciliation/asins/'.self::A.'/unit-spec')->assertOk()
            ->assertSee('<option value="stick pack" selected>', false)->assertSee('value="Made-up Lemon"', false);
        $this->actingAs($viewer)->get('/tools/catalog-reconciliation/asins/NOTANASIN1/unit-spec')->assertNotFound();

        $this->actingAs($viewer)->put('/tools/catalog-reconciliation/asins/'.self::A.'/unit-spec', ['form' => 'stick pack', 'unit_basis' => 'serving', 'units_per_pack' => 20, 'total_servings' => 20, 'flavour' => 'Made-up Lemon'])
            ->assertRedirect()->assertSessionHas('status', 'Unit spec saved.');
        $this->actingAs($viewer)->put('/tools/catalog-reconciliation/asins/'.self::A.'/unit-spec', ['form' => 'jar'])->assertSessionHasErrors('form');

        Carbon::setTestNow('2026-11-25 12:00:00');
        $this->actingAs($viewer)->put('/tools/catalog-reconciliation/asins/'.self::A.'/unit-spec', ['form' => 'stick pack', 'unit_basis' => 'serving', 'units_per_pack' => 30, 'total_servings' => 30, 'flavour' => 'Made-up Lemon'])->assertRedirect();

        $specs = DB::table('product_unit_specs')->where('asin', self::A)->orderBy('id')->get();
        $this->assertCount(2, $specs);
        $this->assertSame(['2026-11-24', null], [substr((string) $specs[0]->valid_to, 0, 10), $specs[1]->valid_to]);
        $this->assertSame([20, 30], [(int) $specs[0]->units_per_pack, (int) $specs[1]->units_per_pack]);
        $this->assertSame($viewer->id, (int) $specs[1]->updated_by);
        $this->actingAs($viewer)->get('/tools/catalog-reconciliation/asins/'.self::A.'/unit-spec')->assertOk()->assertSee('Earlier specs');
    }

    public function test_unit_specs_upload_from_a_csv_and_bad_rows_are_reported(): void
    {
        Product::create(['asin' => self::A, 'sku' => 'SKU-A', 'title' => 'Made-up Mix', 'type' => 'X', 'active' => true]);
        DB::table('product_unit_specs')->insert(['asin' => self::A, 'form' => 'tub', 'net_weight_g' => 900, 'valid_from' => '2026-11-01']);
        $csv = "\xEF\xBB\xBFASIN,unit_basis,units_per_pack,total_servings\n".self::A.",serving,1,45\n".self::B.",litre,1,1\nnot-asin,serving,1,1\n";

        $this->actingAs($this->viewer('catalog-reconciliation'))->post('/tools/catalog-reconciliation/unit-specs/upload', [
            'file' => UploadedFile::fake()->createWithContent('specs.csv', $csv),
        ])->assertRedirect('/tools/catalog-reconciliation')->assertSessionHas('status', '1 saved, 0 unchanged.')->assertSessionHas('warning');

        $spec = DB::table('product_unit_specs')->where('asin', self::A)->whereNull('valid_to')->sole();
        $this->assertSame(['tub', 'serving', 1, 45.0, 900.0], [$spec->form, $spec->unit_basis, (int) $spec->units_per_pack, (float) $spec->total_servings, (float) $spec->net_weight_g], 'Columns left out keep their value.');
        $this->assertSame(0, DB::table('product_unit_specs')->where('asin', self::B)->count());
    }
}
