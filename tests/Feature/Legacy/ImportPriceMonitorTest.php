<?php

namespace Tests\Feature\Legacy;

use App\Cutover\Cutover;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `legacy:import-price-monitor`, `compare:price-monitor` and `pricing:prune`
 * (Phase 2 plan, step 2) against a made-up old database. Every value is
 * invented.
 */
class ImportPriceMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $schema = Schema::connection('legacy');
        foreach (['price_checks', 'scan_runs', 'price_monitor_alert_recipients', 'price_monitor_alert_settings', 'products'] as $table) {
            $schema->dropIfExists($table);
        }
        // The old app's tables, as its migrations made them.
        $schema->create('scan_runs', function (Blueprint $t) {
            $t->id();
            $t->date('run_date')->unique();
            $t->string('status');
            $t->unsignedInteger('total_items')->default(0);
            $t->unsignedInteger('done_items')->default(0);
            $t->unsignedInteger('consecutive_blocks')->default(0);
            $t->string('note')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->dateTime('last_ran_at')->nullable();
        });
        $schema->create('price_checks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('scan_run_id');
            $t->unsignedBigInteger('product_id');
            $t->string('province_code', 2);
            $t->dateTime('checked_at');
            $t->decimal('price', 10, 2)->nullable();
            $t->decimal('page_list_price', 10, 2)->nullable();
            $t->string('seller', 80)->nullable();
            $t->boolean('blocked')->default(false);
            $t->string('delivery_text', 120)->nullable();
            $t->smallInteger('delivery_days')->nullable();
            $t->decimal('discount_pct', 5, 1)->nullable();
            $t->decimal('over_cost_pct', 5, 1)->nullable();
            $t->string('status');
        });
        $schema->create('products', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->string('sku')->nullable();
            $t->string('title');
            $t->decimal('list_price', 10, 2)->nullable();
            $t->decimal('cost', 10, 2)->nullable();
        });
        $schema->create('price_monitor_alert_recipients', function (Blueprint $t) {
            $t->id();
            $t->string('email');
            $t->timestamps();
        });
        $schema->create('price_monitor_alert_settings', function (Blueprint $t) {
            $t->id();
            $t->text('categories');
            $t->timestamps();
        });

        $old = DB::connection('legacy');
        $old->table('scan_runs')->insert([
            ['id' => 7, 'run_date' => '2026-11-01', 'status' => 'complete', 'total_items' => 6, 'done_items' => 6, 'started_at' => '2026-11-01 00:00:05', 'completed_at' => '2026-11-01 00:20:00', 'last_ran_at' => '2026-11-01 00:20:00'],
            ['id' => 8, 'run_date' => '2026-11-02', 'status' => 'in_progress', 'total_items' => 6, 'done_items' => 1, 'started_at' => '2026-11-02 00:00:05', 'completed_at' => null, 'last_ran_at' => '2026-11-02 00:25:00'],
        ]);
        $check = fn (int $id, array $values) => $values + ['id' => $id, 'scan_run_id' => 7, 'product_id' => 3, 'province_code' => 'ON', 'checked_at' => '2026-11-01 00:01:00',
            'price' => null, 'page_list_price' => null, 'seller' => null, 'blocked' => false, 'delivery_text' => null, 'delivery_days' => null, 'discount_pct' => null, 'over_cost_pct' => null];
        $old->table('price_checks')->insert([
            $check(101, ['price' => 19.99, 'page_list_price' => 24.99, 'seller' => 'Amazon.ca', 'delivery_text' => 'Tomorrow, November 2', 'delivery_days' => 1, 'discount_pct' => 10.1, 'over_cost_pct' => 50.0, 'status' => 'discounted']),
            $check(102, ['price' => 9.50, 'seller' => 'Made-up Seller', 'over_cost_pct' => -5.0, 'status' => 'belowcost', 'province_code' => 'BC']),
            $check(103, ['seller' => 'Fetch failed', 'status' => 'nooffer', 'province_code' => 'AB']),
            $check(104, ['seller' => 'Unavailable', 'status' => 'nooffer', 'province_code' => 'QC']),
            $check(105, ['seller' => 'No buy box', 'status' => 'nooffer', 'product_id' => 4]),
            $check(106, ['seller' => 'Bot check', 'blocked' => true, 'status' => 'blocked', 'product_id' => 4, 'province_code' => 'BC']),
        ]);
        // The products, in both apps (legacy:import-products keeps them the same), for the dashboard figures.
        foreach ([3 => 'B0MADEUP03', 4 => 'B0MADEUP04'] as $id => $asin) {
            $old->table('products')->insert(['id' => $id, 'asin' => $asin, 'sku' => $asin.'-SKU', 'title' => 'Made-up '.$asin, 'list_price' => 22.00, 'cost' => 10.00]);
            DB::table('products')->insert(['id' => $id, 'asin' => $asin, 'sku' => $asin.'-SKU', 'title' => 'Made-up '.$asin, 'type' => 'DRINK_FLAVORED', 'list_price' => 22.00, 'cost' => 10.00, 'active' => true]);
        }
        $old->table('price_monitor_alert_recipients')->insert(['id' => 1, 'email' => 'alerts@example.com', 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
        $old->table('price_monitor_alert_settings')->insert(['id' => 1, 'categories' => '["nearcost"]', 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
    }

    public function test_it_copies_every_check_with_its_status_split_by_the_old_seller_column(): void
    {
        $this->artisan('legacy:import-price-monitor')->expectsOutputToContain('Import complete')->assertSuccessful();

        $this->assertSame(
            [101 => 'ok', 102 => 'ok', 103 => 'fetch_failed', 104 => 'unavailable', 105 => 'no_offer', 106 => 'blocked'],
            DB::table('price_observations')->orderBy('id')->pluck('status', 'id')->all(),
        );
        $first = DB::table('price_observations')->find(101);
        $this->assertSame(['old_app', 'discounted', '19.99', 'Amazon.ca', '2026-11-01 00:01:00'], [$first->source, $first->evaluation, (string) $first->price, $first->seller, (string) $first->observed_at]);
        $this->assertSame(['old_app', 'old_app'], DB::table('scan_runs')->orderBy('id')->pluck('source')->all());
        $this->assertSame(['alerts@example.com'], DB::table('price_monitor_alert_recipients')->pluck('email')->all());

        $this->artisan('compare:price-monitor')->expectsOutputToContain('Everything matches')->assertSuccessful();
    }

    public function test_a_second_run_copies_only_new_checks_and_updates_runs_in_progress(): void
    {
        $this->artisan('legacy:import-price-monitor')->assertSuccessful();
        DB::table('price_observations')->where('id', 101)->update(['seller' => 'Changed here']);

        $old = DB::connection('legacy');
        $old->table('scan_runs')->where('id', 8)->update(['status' => 'complete', 'done_items' => 6]);
        $old->table('price_checks')->insert(['id' => 107, 'scan_run_id' => 8, 'product_id' => 3, 'province_code' => 'ON', 'checked_at' => '2026-11-02 00:01:00', 'price' => 20.00, 'seller' => 'Amazon.ca', 'blocked' => false, 'status' => 'ok']);

        $this->artisan('legacy:import-price-monitor')->assertSuccessful();

        $this->assertSame('ok', DB::table('price_observations')->find(107)->status);
        $this->assertSame('complete', DB::table('scan_runs')->find(8)->status);
        $this->assertSame('Changed here', DB::table('price_observations')->find(101)->seller, 'only checks past the last copied ID are read');

        // The comparison sees the changed row; --full puts it right.
        $this->artisan('compare:price-monitor')->expectsOutputToContain('1 section(s) differ')->assertFailed();
        $this->artisan('legacy:import-price-monitor', ['--full' => true])->assertSuccessful();
        $this->artisan('compare:price-monitor')->expectsOutputToContain('Everything matches')->assertSuccessful();
    }

    /** The dashboard figures are worked out from each app's own tables, so a change that moves a product between categories shows there too. */
    public function test_the_dashboard_figures_differ_when_a_copied_check_is_judged_differently(): void
    {
        $this->artisan('legacy:import-price-monitor')->assertSuccessful();
        DB::table('price_observations')->where('id', 101)->update(['evaluation' => 'ok']);

        $this->artisan('compare:price-monitor')
            ->expectsOutputToContain('2 section(s) differ')
            ->assertFailed();
    }

    public function test_this_apps_own_runs_and_observations_are_left_alone_and_not_compared(): void
    {
        $run = DB::table('scan_runs')->insertGetId(['id' => 500, 'run_date' => '2026-11-03', 'status' => 'complete', 'source' => 'new_app', 'tier' => 'A']);
        DB::table('price_observations')->insert(['id' => 900, 'scan_run_id' => $run, 'product_id' => 3, 'province_code' => 'ON', 'observed_at' => '2026-11-03 04:00:00', 'source' => 'new_app', 'status' => 'ok', 'evaluation' => 'ok', 'price' => 18.00]);

        $this->artisan('legacy:import-price-monitor')->assertSuccessful();

        $this->assertNotNull(DB::table('price_observations')->find(900));
        $this->assertSame('new_app', DB::table('scan_runs')->find(500)->source);
        $this->artisan('compare:price-monitor')->expectsOutputToContain('Everything matches')->assertSuccessful();
    }

    public function test_a_dry_run_saves_nothing(): void
    {
        $this->artisan('legacy:import-price-monitor', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();

        $this->assertSame(0, DB::table('price_observations')->count());
        $this->assertSame(0, DB::table('scan_runs')->count());
    }

    public function test_it_refuses_once_the_pricing_group_has_moved(): void
    {
        Cutover::markMoved('pricing');

        $this->artisan('legacy:import-price-monitor')->expectsOutputToContain('This app owns its data now')->assertFailed();
        $this->assertSame(0, DB::table('price_observations')->count());
    }

    public function test_prune_deletes_only_observations_past_retention_and_old_scan_queues(): void
    {
        $this->travelTo('2026-11-20 12:00:00');
        $this->artisan('legacy:import-price-monitor')->assertSuccessful();
        DB::table('price_observations')->where('id', 101)->update(['observed_at' => '2023-11-01 00:00:00']);
        DB::table('scan_queue')->insert([
            ['scan_run_id' => 7, 'product_id' => 3, 'province_code' => 'ON', 'status' => 'done'],
            ['scan_run_id' => 8, 'product_id' => 3, 'province_code' => 'ON', 'status' => 'done'],
        ]);
        DB::table('scan_runs')->where('id', 8)->update(['run_date' => '2026-11-19']);

        $this->artisan('pricing:prune', ['--pause-ms' => 0])
            ->expectsOutputToContain('Deleted 1 price observation(s) older than 1095 days, 0 offer(s) older than 1095 days and 1 queue row(s)')
            ->assertSuccessful();

        $this->assertNull(DB::table('price_observations')->find(101));
        $this->assertSame(5, DB::table('price_observations')->count());
        $this->assertSame([8], DB::table('scan_queue')->pluck('scan_run_id')->all());
    }

    public function test_the_pricing_tasks_are_registered(): void
    {
        $this->assertSame(
            ['legacy:import-price-monitor' => '45 * * * *', 'pricing:prune' => '25 3 * * *'],
            DB::table('scheduled_tasks')->whereIn('command', ['legacy:import-price-monitor', 'pricing:prune'])->orderBy('command')->pluck('cron_expression', 'command')->all(),
        );
        $this->assertSame(['ON', 'BC', 'AB', 'QC'], DB::table('provinces')->pluck('code')->sortBy(fn ($c) => array_search($c, ['ON', 'BC', 'AB', 'QC']))->values()->all());
    }
}
