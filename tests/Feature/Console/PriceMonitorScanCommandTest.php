<?php

namespace Tests\Feature\Console;

use App\Models\PriceObservation;
use App\Models\Product;
use App\Models\Province;
use App\Models\ScanQueueItem;
use App\Models\ScanRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PriceMonitorScanCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['price_monitor.provider' => 'demo']);
    }

    private function makeActiveProduct(string $asin = 'B000000001'): Product
    {
        return Product::create([
            'asin' => $asin, 'sku' => 'SKU-1', 'title' => 'Test Product', 'type' => 'DRINK_FLAVORED',
            'list_price' => 20.00, 'cost' => 10.00, 'active' => true,
        ]);
    }

    public function test_a_fresh_run_builds_the_queue_and_scrapes_every_product_province_pair(): void
    {
        $this->makeActiveProduct();

        $this->artisan('price-monitor:scan')->assertSuccessful();

        $run = ScanRun::firstWhere('run_date', today()->toDateString());
        $this->assertNotNull($run);
        $this->assertSame('complete', $run->status);
        $this->assertSame(4, $run->total_items); // 1 product x 4 provinces
        $this->assertSame(4, $run->done_items);
        $this->assertSame(4, PriceObservation::count());
        $this->assertSame(0, ScanQueueItem::where('status', 'pending')->count());
    }

    public function test_running_again_the_same_day_is_a_no_op_once_complete(): void
    {
        $this->makeActiveProduct();
        $this->artisan('price-monitor:scan')->assertSuccessful();

        $checksBefore = PriceObservation::count();

        $this->artisan('price-monitor:scan')->assertSuccessful();

        $this->assertSame($checksBefore, PriceObservation::count());
    }

    public function test_inactive_products_are_excluded_from_the_queue(): void
    {
        $this->makeActiveProduct('B000000001');
        Product::create([
            'asin' => 'B000000002', 'sku' => 'SKU-2', 'title' => 'Inactive Product', 'type' => 'DRINK_FLAVORED',
            'list_price' => 20.00, 'cost' => 10.00, 'active' => false,
        ]);

        $this->artisan('price-monitor:scan')->assertSuccessful();

        $run = ScanRun::firstWhere('run_date', today()->toDateString());
        $this->assertSame(4, $run->total_items); // only the active product x 4 provinces
    }

    public function test_a_resumed_run_only_scrapes_the_remaining_pending_items(): void
    {
        $product = $this->makeActiveProduct();

        $run = ScanRun::create([
            'run_date' => today()->toDateString(),
            'status' => 'in_progress',
            'total_items' => 4,
            'done_items' => 1,
            'started_at' => now(),
            'last_ran_at' => now(),
        ]);

        $provinces = Province::pluck('code');
        foreach ($provinces as $i => $code) {
            ScanQueueItem::create([
                'scan_run_id' => $run->id,
                'product_id' => $product->id,
                'province_code' => $code,
                'status' => $i === 0 ? 'done' : 'pending',
            ]);
        }

        $this->artisan('price-monitor:scan')->assertSuccessful();

        $this->assertSame('complete', $run->fresh()->status);
        $this->assertSame(3, PriceObservation::count()); // only the 3 that were pending
    }

    /**
     * Phase 2: the old app's runs are copied here (source = old_app). The
     * scan must start its own run for the day, never resume or skip because
     * of a copied one.
     */
    public function test_a_run_copied_from_the_old_app_for_today_is_not_taken_as_this_apps_own(): void
    {
        $this->makeActiveProduct();
        $copied = ScanRun::create(['run_date' => today()->toDateString(), 'status' => 'complete', 'source' => 'old_app', 'total_items' => 4, 'done_items' => 4]);

        $this->artisan('price-monitor:scan')->assertSuccessful();

        $own = ScanRun::where('source', 'new_app')->firstWhere('run_date', today()->toDateString());
        $this->assertNotNull($own);
        $this->assertNotSame($copied->id, $own->id);
        $this->assertSame(4, PriceObservation::where('scan_run_id', $own->id)->count());
    }

    public function test_observations_keep_the_old_evaluation_and_get_a_status(): void
    {
        $this->makeActiveProduct();

        $this->artisan('price-monitor:scan')->assertSuccessful();

        $observation = PriceObservation::first();
        $this->assertSame('new_app', $observation->source);
        $this->assertContains($observation->evaluation, ['ok', 'discounted', 'belowcost', 'nodata']);
        $this->assertSame('ok', $observation->status, 'the demo provider always prices a product that has a list price');
    }

    public function test_no_active_products_fails_gracefully(): void
    {
        $this->artisan('price-monitor:scan')->assertFailed();

        $this->assertNull(ScanRun::firstWhere('run_date', today()->toDateString()));
    }
}
