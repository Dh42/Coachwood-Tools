<?php

namespace Tests\Feature\Legacy;

use App\Cutover\Cutover;
use App\Models\ScheduledTask;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

/**
 * `legacy:import-margin`, `legacy:import-cost-changes` and `compare:margin`
 * (Phase 3, batch 2) against a made-up old database. Every value is invented.
 */
class ImportMarginTest extends TestCase
{
    use RefreshDatabase, WeeklyCosts;

    private const OLD = ['nrp_deduction_rates', 'nrp_params', 'ppm_params', 'ppm_cost_scenarios', 'deal_funding_asks', 'product_cost_changes', 'nrp_cost_current'];

    private string $week;

    protected function setUp(): void
    {
        parent::setUp();
        $schema = Schema::connection('legacy');
        foreach (self::OLD as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('nrp_deduction_rates', function (Blueprint $t) {
            $t->id();
            $t->string('rate_key');
            $t->decimal('rate_pct', 6, 3);
            $t->string('base_type');
            $t->unsignedTinyInteger('display_order');
            $t->dateTime('effective_from');
            $t->string('reason')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
        });
        $schema->create('nrp_params', function (Blueprint $t) {
            $t->id();
            $t->dateTime('effective_from');
            $t->string('owner');
            $t->string('unit_basis');
            $t->string('lump_sum_allocation_method');
            $t->decimal('variance_threshold_pct', 6, 2);
            $t->boolean('below_cogs_alert_enabled');
            $t->string('reason')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
        });
        $schema->create('ppm_params', function (Blueprint $t) {
            $t->id();
            $t->dateTime('effective_from');
            $t->string('owner');
            $t->decimal('ppm_warning_threshold_pct', 6, 2);
            $t->decimal('ppm_critical_threshold_pct', 6, 2);
            $t->boolean('unsupported_ppm_critical');
            $t->decimal('decline_rate_threshold_pct', 6, 2);
            $t->unsignedInteger('min_shipped_units_window');
            $t->string('reason')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
        });
        $schema->create('ppm_cost_scenarios', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->decimal('proposed_new_cost', 10, 4);
            $t->dateTime('effective_from');
            $t->boolean('is_active');
            $t->string('reason')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
        });
        $schema->create('deal_funding_asks', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->string('event_name');
            $t->date('event_date');
            $t->decimal('deal_price', 10, 2);
            $t->decimal('funding_per_unit', 10, 2);
            $t->decimal('cost_at_time', 10, 2);
            $t->string('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        $schema->create('product_cost_changes', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->decimal('old_cost', 10, 2)->nullable();
            $t->decimal('new_cost', 10, 2);
            $t->date('effective_date');
            $t->string('expected_demand_impact')->nullable();
            $t->boolean('is_active');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('nrp_cost_current', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedInteger('shipped_units');
            $t->decimal('shipped_revenue', 12, 2)->nullable();
            $t->decimal('shipped_cogs', 12, 2)->nullable();
            $t->decimal('effective_contra_cogs', 12, 2)->nullable();
            $t->decimal('effective_sales_discount', 12, 2)->nullable();
        });

        $old = DB::connection('legacy');
        $old->table('nrp_deduction_rates')->insert(['id' => 4, 'rate_key' => 'coop', 'rate_pct' => 3.5, 'base_type' => 'gross', 'display_order' => 3, 'effective_from' => '2026-08-01 00:00:00']);
        $old->table('nrp_params')->insert(['id' => 1, 'effective_from' => '2026-08-01 00:00:00', 'owner' => 'Marketplace', 'unit_basis' => 'received', 'lump_sum_allocation_method' => 'pro_rata_units', 'variance_threshold_pct' => 15, 'below_cogs_alert_enabled' => true]);
        $old->table('ppm_params')->insert(['id' => 2, 'effective_from' => '2026-08-01 00:00:00', 'owner' => 'Marketplace', 'ppm_warning_threshold_pct' => 15, 'ppm_critical_threshold_pct' => 5, 'unsupported_ppm_critical' => true, 'decline_rate_threshold_pct' => 20, 'min_shipped_units_window' => 30]);
        $old->table('ppm_cost_scenarios')->insert(['id' => 9, 'asin' => 'B0MADEUP01', 'proposed_new_cost' => 11.5, 'effective_from' => '2026-09-01 00:00:00', 'is_active' => true]);
        $old->table('deal_funding_asks')->insert(['id' => 6, 'asin' => 'B0MADEUP01', 'event_name' => 'Made-up Deal Days', 'event_date' => '2026-10-07', 'deal_price' => 20, 'funding_per_unit' => 2.5, 'cost_at_time' => 12, 'created_at' => '2026-10-10 10:00:00', 'updated_at' => '2026-10-10 10:00:00']);
        $old->table('product_cost_changes')->insert(['id' => 3, 'asin' => 'B0MADEUP01', 'old_cost' => 12, 'new_cost' => 13, 'effective_date' => '2026-11-01', 'is_active' => true, 'created_at' => '2026-10-15 10:00:00']);

        // One settled week, the same on both sides.
        $this->week = Carbon::today()->subWeeks(4)->startOfWeek(Carbon::SUNDAY)->toDateString();
        $row = ['asin' => 'B0MADEUP01', 'period_start' => $this->week, 'period_end' => Carbon::parse($this->week)->addDays(6)->toDateString(),
            'shipped_units' => 40, 'shipped_revenue' => 800, 'shipped_cogs' => 480, 'effective_contra_cogs' => 40, 'effective_sales_discount' => 8];
        $old->table('nrp_cost_current')->insert($row);
        $this->weeklyCost($row);
    }

    public function test_it_copies_the_margin_tables_and_everything_matches(): void
    {
        $this->artisan('legacy:import-margin')->assertSuccessful();
        $this->artisan('legacy:import-cost-changes')->assertSuccessful();

        $this->assertSame('coop', DB::table('nrp_deduction_rates')->where('id', 4)->value('rate_key'));
        $this->assertSame('Made-up Deal Days', DB::table('deal_funding_asks')->where('id', 6)->value('event_name'));
        $this->assertSame(1, DB::table('product_cost_changes')->count());

        $this->artisan('compare:margin')->expectsOutputToContain('1 ASINs in both, 0 outside')->expectsOutputToContain('Everything matches.')->assertSuccessful();
    }

    public function test_a_weekly_cost_difference_is_reported_without_values(): void
    {
        $this->artisan('legacy:import-margin')->assertSuccessful();
        $this->artisan('legacy:import-cost-changes')->assertSuccessful();
        DB::table('amazon_asin_weekly_metrics')->update(['contra_cogs' => 60]);

        $this->artisan('compare:margin')->expectsOutputToContain('1 outside 0.5% (effective_contra_cogs: 1)')
            ->doesntExpectOutputToContain('B0MADEUP01')->assertFailed();
    }

    public function test_the_margin_import_stops_after_the_move_but_cost_changes_keep_copying(): void
    {
        $this->artisan('legacy:import-margin', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, DB::table('deal_funding_asks')->count());

        Cutover::markMoved('margin');
        $this->artisan('legacy:import-margin')->assertFailed();
        $this->assertSame(0, DB::table('deal_funding_asks')->count());

        $this->artisan('legacy:import-cost-changes')->assertSuccessful();
        $this->assertSame(1, DB::table('product_cost_changes')->count());
    }

    public function test_the_imports_are_scheduled_before_the_day_starts(): void
    {
        $this->assertSame('55 10 * * *', ScheduledTask::where('command', 'legacy:import-margin')->sole()->cron_expression);
        $this->assertSame('57 10 * * *', ScheduledTask::where('command', 'legacy:import-cost-changes')->sole()->cron_expression);
    }
}
