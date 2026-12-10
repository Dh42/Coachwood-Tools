<?php

namespace Tests\Feature\ControlCentre;

use App\Incidents\Digest;
use App\Incidents\Engine;
use App\Models\ExceptionParams;
use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\Incident;
use App\Models\IncidentRule;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\PpmParams;
use App\Models\Product;
use App\Models\User;
use App\Notifications\ControlCentreDigestNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ForecastEngineFixtures;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

/**
 * The exception engine (Phase 4, batch 1; spec 11.1 to 11.4): each rule,
 * grouping, exposure, clearing, the completeness hold, shadow and the
 * digest. Today is 2026-11-30 (a Monday). Every value is invented.
 */
class ExceptionEngineTest extends TestCase
{
    use ForecastEngineFixtures, RefreshDatabase, WeeklyCosts;

    private const ASIN = 'B0MADEUP01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00:00');
        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-30');
    }

    private function evaluate(?CarbonImmutable $day = null): array
    {
        return app(Engine::class)->run($day ?? $this->today());
    }

    /** A product with Amazon's cost $20 and COGS $8, so contribution is $12 without a net realized price. */
    private function costedProduct(string $asin = self::ASIN): Product
    {
        $product = $this->product($asin);
        $product->update(['cost' => 20, 'cogs' => 8]);

        return $product;
    }

    /** The sales ledger complete for the week the sales rules look at (to today minus 3 days). */
    private function salesComplete(): void
    {
        $this->salesCoverage($this->today()->subDays(9), $this->today()->subDays(3));
    }

    /** A live demand run of $weekly units a week from this Sunday, for $weeks weeks. */
    private function liveDemand(float $weekly, string $asin = self::ASIN, int $weeks = 26, string $origin = '2026-11-28'): ForecastRun
    {
        $run = ForecastRun::firstOrCreate(['model_key' => 'flat90', 'origin_date' => $origin],
            ['is_live' => true, 'params_id' => ForecastParams::current()->id, 'status' => 'ok', 'created_at' => now()]);
        $sunday = CarbonImmutable::parse($origin)->addDay();
        for ($w = 0; $w < $weeks; $w++) {
            DB::table('forecast_result_weeks')->insert(['run_id' => $run->id, 'asin' => $asin, 'week_start' => $sunday->addWeeks($w)->toDateString(), 'mean_units' => $weekly]);
        }

        return $run;
    }

    /** A live PO forecast run with these algorithmic events for one ASIN. */
    private function livePo(array $events, string $runAt = '2026-11-30 11:30:00', string $asin = self::ASIN): PoForecastRun
    {
        $run = PoForecastRun::create(['parameter_version_id' => $this->forecastParams()->id, 'run_at' => $runAt, 'asin_count' => 1, 'simulator' => 'current', 'is_shadow' => false]);
        PoForecastResult::create(['run_id' => $run->id, 'asin' => $asin, 'algorithmic_events_json' => $events, 'bulk_buy_units_in_horizon' => 0,
            'total_units_low' => 0, 'total_units_mid' => 0, 'total_units_high' => 0, 'is_overstock_suppressed' => false]);

        return $run;
    }

    private function priceEvent(Product $product): int
    {
        return DB::table('price_events')->insertGetId(['product_id' => $product->id, 'province_scope' => 'ALL', 'last_old_observed_at' => '2026-11-20 10:00',
            'first_new_observed_at' => '2026-11-21 10:00', 'deepest_observed_at' => '2026-11-21 10:00', 'last_observed_at' => '2026-11-29 10:00',
            'old_price' => 40, 'median_30d' => 40, 'new_price' => 30, 'current_price' => 30, 'depth_pct' => 25, 'vs_30d_median_pct' => -25,
            'opened_by' => 'previous', 'alert' => true, 'status' => 'open', 'algorithm_version' => 'v1',
            'params_id' => DB::table('price_event_params')->value('id'), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function offers(string $asin, array $rows, string $at = '2026-11-29 09:00:00'): void
    {
        $product = Product::where('asin', $asin)->firstOrFail();
        foreach ($rows as $r) {
            DB::table('offer_observations')->insert($r + ['product_id' => $product->id, 'asin' => $asin, 'observed_at' => $at, 'offers_status' => 'Success',
                'shipping' => 0, 'is_buy_box_winner' => false, 'is_featured_merchant' => true, 'total_offer_count' => count($rows)]);
        }
    }

    private function stockForecast(string $asin, string $stockOut, ?string $arrival, float $daily = 10): void
    {
        DB::table('stock_forecast')->insert(['product_id' => Product::where('asin', $asin)->value('id'), 'run_date' => '2026-11-30', 'asin' => $asin, 'sku' => 'SKU-'.$asin,
            'avg_daily_sales' => $daily, 'current_inventory_units' => 50, 'inventory_as_of_date' => '2026-11-29', 'simple_days_of_stock' => 5,
            'projected_stockout_date' => $stockOut, 'next_po_arrival_date' => $arrival, 'next_po_incoming_units' => $arrival ? 300 : null,
            'risk_status' => 'at_risk', 'created_at' => now()]);
    }

    public function test_a_price_event_and_a_stock_out_on_one_product_are_one_incident_whose_exposure_is_the_largest_not_the_sum(): void
    {
        $product = $this->costedProduct();
        $this->salesComplete();
        $this->liveDemand(70);
        $eventId = $this->priceEvent($product);
        $this->stockForecast(self::ASIN, '2026-12-05', null);

        $result = $this->evaluate();

        $this->assertSame(1, $result['opened']);
        $incident = Incident::sole();
        $this->assertSame(['price_event', 'stock_out'], $incident->signals->pluck('signal_type')->sort()->values()->all());
        // Price event: 4 weeks × 70 units at $30 = $8,400 of Amazon sales, no weighted figure.
        $price = $incident->signals->firstWhere('signal_type', 'price_event');
        $this->assertSame(8400.0, $price->gross_at_risk);
        $this->assertNull($price->weighted_exposure);
        $this->assertEquals(2800, $price->evidence_json['amazon_margin_impact_4w'], '280 units × the $10 drop');
        $this->assertSame('price_events', $price->source_table);
        $this->assertSame($eventId, $price->source_id);
        // Stock-out: 10 a day × 14 days (no PO due) = 140 units × $12 contribution, and × $20 cost.
        $stock = $incident->signals->firstWhere('signal_type', 'stock_out');
        $this->assertSame(1680.0, $stock->weighted_exposure);
        $this->assertSame(2800.0, $stock->gross_at_risk);
        // The incident takes each figure's largest, never a sum.
        $this->assertSame(1680.0, $incident->weighted_exposure);
        $this->assertSame(8400.0, $incident->gross_at_risk);
        $this->assertSame('stock_out', $incident->primary_type);
        $this->assertTrue($incident->in_shadow, 'every rule starts in shadow');
    }

    public function test_contribution_uses_net_realized_price_less_cogs_when_there_is_one(): void
    {
        $this->costedProduct();
        $this->salesComplete();
        // 10 units shipped, $150 shipped COGS, no contra-COGS: a net of $15 a unit.
        $this->weeklyCost(['asin' => self::ASIN, 'period_start' => '2026-11-15', 'period_end' => '2026-11-21', 'shipped_units' => 10, 'shipped_revenue' => 300, 'shipped_cogs' => 150, 'effective_contra_cogs' => 0]);
        $this->stockForecast(self::ASIN, '2026-12-05', null);

        $this->evaluate();

        $signal = Incident::sole()->signals->sole();
        $this->assertSame('net realized price less COGS', $signal->evidence_json['contribution']['basis']);
        $this->assertSame(7.0, (float) $signal->evidence_json['contribution']['value'], '$15 net less $8 COGS');
        $this->assertSame(980.0, $signal->weighted_exposure);
    }

    public function test_a_stock_out_on_the_forecast_engines_verdict_uses_the_forecasts_daily_rate(): void
    {
        $this->costedProduct();
        $this->salesComplete();
        $this->stockForecast(self::ASIN, '2026-12-05', null);
        // Decision 2026-12-10: the row's verdict came from the forecast, at 20 a day against a 30-day average of 10.
        DB::table('stock_forecast')->update(['basis' => 'forecast', 'forecast_daily_units' => 20]);

        $this->evaluate();

        $signal = Incident::sole()->signals->sole();
        $this->assertSame('stock_out@2', $signal->rule_version);
        $this->assertEquals([280, 20, 'forecast'], [$signal->evidence_json['lost_units'], $signal->evidence_json['daily_units'], $signal->evidence_json['basis']], '20 a day × 14 days');
        $this->assertSame(3360.0, $signal->weighted_exposure);
    }

    public function test_a_stock_out_with_a_po_arriving_in_time_is_not_flagged(): void
    {
        $this->costedProduct();
        $this->salesComplete();
        $this->stockForecast(self::ASIN, '2026-12-05', '2026-12-04');

        $this->evaluate();

        $this->assertSame(0, Incident::count());
    }

    public function test_another_seller_undercutting_amazon_or_amazon_gone_is_a_displacement(): void
    {
        $this->costedProduct();
        $this->costedProduct('B0MADEUP02');
        $this->costedProduct('B0MADEUP03');
        $this->livePo([['date' => '2026-12-07', 'units' => 100], ['date' => '2027-05-01', 'units' => 999]]);
        $this->offers(self::ASIN, [['seller_id' => 'AMAZON', 'is_amazon' => true, 'price' => 30], ['seller_id' => 'S1', 'is_amazon' => false, 'price' => 29]]);
        $this->offers('B0MADEUP02', [['seller_id' => 'S1', 'is_amazon' => false, 'price' => 31]]);
        $this->offers('B0MADEUP03', [['seller_id' => 'AMAZON', 'is_amazon' => true, 'price' => 30], ['seller_id' => 'S1', 'is_amazon' => false, 'price' => 29.6]]);

        $this->evaluate();

        $signals = DB::table('incident_signals')->where('signal_type', 'other_seller')->get()->keyBy(fn ($s) => explode(':', $s->signal_key)[1]);
        $this->assertSame([self::ASIN, 'B0MADEUP02'], $signals->keys()->sort()->values()->all(), '29.60 is only 1.3% under: below the 2% threshold');
        $this->assertStringContainsString('3.3% under', $signals[self::ASIN]->summary);
        $this->assertStringContainsString('no offer', $signals['B0MADEUP02']->summary);
        // 100 wholesale units in the 120 days (the 999 is past it) × $12 × 0.5, and × $20.
        $this->assertSame(600.0, (float) $signals[self::ASIN]->weighted_exposure);
        $this->assertSame(2000.0, (float) $signals[self::ASIN]->gross_at_risk);
    }

    public function test_low_margin_from_the_ppm_band_with_enough_units(): void
    {
        $this->costedProduct();
        $this->costedProduct('B0MADEUP02');
        $this->salesComplete();
        $this->livePo([['date' => '2026-12-07', 'units' => 100]]);
        PpmParams::create(['effective_from' => now()->subDay(), 'owner' => 'Marketplace', 'ppm_warning_threshold_pct' => 15, 'ppm_critical_threshold_pct' => 5,
            'unsupported_ppm_critical' => true, 'decline_rate_threshold_pct' => 20, 'min_shipped_units_window' => 30, 'reason' => 'made-up']);
        // B01: ASP $10, cost $9.80, net PPM 2%: critical. B02: the same but 20 units, under the 30-unit floor.
        foreach ([self::ASIN => 40, 'B0MADEUP02' => 20] as $asin => $units) {
            $this->weeklyCost(['asin' => $asin, 'period_start' => '2026-11-15', 'period_end' => '2026-11-21', 'shipped_units' => $units,
                'shipped_revenue' => 10 * $units, 'shipped_cogs' => 9.8 * $units, 'effective_contra_cogs' => 0, 'effective_sales_discount' => 0]);
        }

        $this->evaluate();

        $signal = DB::table('incident_signals')->where('signal_type', 'low_margin')->sole();
        $this->assertSame('low_margin:'.self::ASIN, $signal->signal_key);
        $this->assertStringContainsString('critical', $signal->summary);
        // 100 units × contribution × 0.5 for critical. Contribution: net $9.80 less $8 COGS = $1.80.
        $this->assertSame(90.0, (float) $signal->weighted_exposure);
    }

    public function test_a_po_over_the_forecast_or_over_cin7_stock_is_a_surge(): void
    {
        $this->costedProduct();
        $this->costedProduct('B0MADEUP02');
        $run = PoForecastRun::create(['parameter_version_id' => $this->forecastParams()->id, 'run_at' => '2026-11-23 11:30:00', 'asin_count' => 2, 'simulator' => 'current', 'is_shadow' => false]);
        foreach ([self::ASIN, 'B0MADEUP02'] as $asin) {
            PoForecastResult::create(['run_id' => $run->id, 'asin' => $asin, 'algorithmic_events_json' => [['date' => '2026-11-30', 'units' => 100]],
                'bulk_buy_units_in_horizon' => 0, 'total_units_low' => 0, 'total_units_mid' => 0, 'total_units_high' => 0, 'is_overstock_suppressed' => false]);
        }
        foreach ([[self::ASIN, 'POA', 200], ['B0MADEUP02', 'POB', 120]] as [$asin, $po, $units]) {
            DB::table('amazon_po_lines')->insert(['source' => 'api', 'po_number' => $po, 'asin' => $asin, 'sku' => 'SKU-'.$asin, 'order_date' => '2026-11-28',
                'requested_quantity' => $units, 'pulled_at' => now(), 'created_at' => now()]);
        }
        // PO Checker found only 50 of B02 eligible in Cin7.
        $import = DB::table('po_imports')->insertGetId(['imported_at' => now(), 'original_filename' => 'made-up.xls', 'is_bulk' => false, 'xls_blob' => 'x']);
        DB::table('po_import_lines')->insert(['import_id' => $import, 'line_index' => 0, 'po_number' => 'POB', 'amazon_sku' => 'SKU-B0MADEUP02', 'asin' => 'B0MADEUP02',
            'requested_qty' => 120, 'accepted_qty' => 0, 'cost' => 20, 'is_caddy' => false]);
        DB::table('po_sku_checks')->insert(['import_id' => $import, 'amazon_sku' => 'SKU-B0MADEUP02', 'eligible_stock' => 50, 'can_fill' => false, 'is_non_batch' => false, 'checked_at' => now()]);

        $this->evaluate();

        $signals = DB::table('incident_signals')->where('signal_type', 'po_surge')->get()->keyBy(fn ($s) => explode(':', $s->signal_key)[1]);
        $this->assertCount(2, $signals);
        $this->assertStringContainsString('200 units against 100 forecast', $signals[self::ASIN]->summary);
        $this->assertSame(1200.0, (float) $signals[self::ASIN]->weighted_exposure, '100 over the forecast × $12');
        $this->assertStringContainsString('70 more than PO Checker found in Cin7', $signals['B0MADEUP02']->summary);
        $this->assertSame(840.0, (float) $signals['B0MADEUP02']->weighted_exposure, '70 short of Cin7 stock × $12; 120 is only 20% over forecast');
    }

    public function test_amazon_not_reordering_while_shoppers_buy_is_a_shortfall(): void
    {
        $this->costedProduct();
        $this->salesComplete();
        // The window: the 4 weeks ending Saturday 2026-11-21. Both forecasts were made before it.
        $this->livePo([['date' => '2026-11-02', 'units' => 100], ['date' => '2026-11-16', 'units' => 100]], '2026-10-20 11:30:00');
        $this->liveDemand(70, self::ASIN, 8, '2026-10-17');
        $this->salesDays(self::ASIN, CarbonImmutable::parse('2026-10-25'), CarbonImmutable::parse('2026-11-21'), 9);
        DB::table('amazon_po_lines')->insert(['source' => 'api', 'po_number' => 'POX', 'asin' => self::ASIN, 'order_date' => '2026-11-02', 'requested_quantity' => 50, 'pulled_at' => now(), 'created_at' => now()]);
        $classification = $this->classificationParams();
        DB::table('po_line_classification')->insert(['po_number' => 'POX', 'asin' => self::ASIN, 'parameter_version_id' => $classification->id, 'line_classification' => 'algorithmic', 'computed_at' => now()]);

        $this->evaluate();

        $signal = DB::table('incident_signals')->where('signal_type', 'po_shortfall')->sole();
        // 50 ordered of 200 expected (25%), while 252 sold of 280 forecast (90%).
        $this->assertStringContainsString('Amazon ordered 50 units in 4 weeks against 200 forecast (25%)', $signal->summary);
        $this->assertStringContainsString('90%', $signal->summary);
        $this->assertSame(1800.0, (float) $signal->weighted_exposure, '150 missing × $12');
    }

    public function test_our_forecast_far_from_amazons_on_a_big_seller_is_a_divergence(): void
    {
        $this->costedProduct();
        $this->salesComplete();
        $this->salesDays(self::ASIN, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-07'), 10);
        DB::table('amazon_asin_daily_facts')->where('asin', self::ASIN)->update(['ordered_revenue' => 300]);
        $this->liveDemand(100);
        $this->amazonForecast(self::ASIN, CarbonImmutable::parse('2026-11-29'), 60);

        $this->evaluate();

        $signal = DB::table('incident_signals')->where('signal_type', 'forecast_divergence')->sole();
        $this->assertStringContainsString('400 units; Amazon\'s is 240 (+67%)', $signal->summary);
        $this->assertSame(1920.0, (float) $signal->weighted_exposure, '160 units apart × $12, as decision exposure');
    }

    public function test_an_overdue_feed_a_quarantined_period_and_a_blocked_scan_are_feed_incidents(): void
    {
        $request = DB::table('amazon_report_requests')->insertGetId(['source_key' => 'vendor-sales-daily', 'source_system' => 'reports_api', 'requested_grain' => 'DAY',
            'status' => 'done', 'completed_at' => '2026-11-25 10:00:00', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('amazon_ingestion_coverage')->insert([
            ['request_id' => $request, 'metric_family' => 'sales_daily', 'period_start' => '2026-11-24', 'period_end' => '2026-11-24', 'expected_grain' => 'DAY', 'status' => 'complete', 'published_at' => '2026-11-25 10:00:00'],
            ['request_id' => $request, 'metric_family' => 'sales_daily', 'period_start' => '2026-11-23', 'period_end' => '2026-11-23', 'expected_grain' => 'DAY', 'status' => 'quarantined', 'published_at' => null],
        ]);
        DB::table('scan_runs')->insert(['run_date' => '2026-11-30', 'status' => 'throttled', 'note' => 'suspected ban: 5 blocks', 'started_at' => '2026-11-30 08:00:00']);

        $result = $this->evaluate();

        $this->assertSame('held', $result['rules']['stock_out']['status'], 'sales for the last week are incomplete');
        $this->assertSame('ok', $result['rules']['data_reliability']['status'], 'it runs regardless');
        $incidents = Incident::orderBy('subject_key')->get();
        $this->assertSame(['subject:amazon.ca scan', 'subject:feed:sales_daily'], $incidents->pluck('subject_key')->all());
        $feed = $incidents->last();
        $this->assertSame(['feed:sales_daily:overdue', 'feed:sales_daily:quarantined'], $feed->signals->pluck('signal_key')->sort()->values()->all());
        $this->assertNull($feed->weighted_exposure);
    }

    public function test_incomplete_sales_hold_the_sales_rules_and_keep_their_signals(): void
    {
        $this->costedProduct();
        $this->salesComplete();
        $this->stockForecast(self::ASIN, '2026-12-05', null);
        $this->evaluate();
        $this->assertSame(1, DB::table('incident_signals')->whereNull('cleared_at')->count());

        // Next day, a day of sales is missing; the stock-out no longer shows, but the rule can't run.
        DB::table('stock_forecast')->delete();
        $result = $this->evaluate($this->today()->addDay());

        $this->assertSame('held', $result['rules']['stock_out']['status']);
        $this->assertSame(1, DB::table('incident_signals')->whereNull('cleared_at')->count(), 'a held rule clears nothing');
    }

    public function test_a_signal_not_found_again_clears_and_the_incident_resolves_itself_after_7_clear_days(): void
    {
        $this->costedProduct();
        $this->salesComplete();
        $this->stockForecast(self::ASIN, '2026-12-05', null);
        $this->evaluate();
        DB::table('stock_forecast')->delete();

        $this->evaluate();
        $incident = Incident::sole();
        $this->assertNotNull($incident->signals->sole()->cleared_at);
        $this->assertSame('open', $incident->status);
        $this->assertNotNull($incident->all_clear_since);

        $this->travel(8)->days();
        $this->salesCoverage($this->today()->subDays(2), $this->today()->addDays(5));
        $this->evaluate(CarbonImmutable::parse('2026-12-08'));
        $incident->refresh();
        $this->assertSame('resolved', $incident->status);
        $this->assertNull($incident->resolved_by);
        $this->assertStringContainsString('Resolved automatically', $incident->resolution_note);
    }

    public function test_a_finding_after_a_resolved_incident_opens_a_new_one(): void
    {
        $this->costedProduct();
        $this->salesComplete();
        $this->stockForecast(self::ASIN, '2026-12-05', null);
        $this->evaluate();
        Incident::sole()->update(['status' => 'resolved', 'resolved_at' => now()]);

        $this->evaluate();

        $this->assertSame(2, Incident::count());
        $this->assertSame(1, Incident::unresolved()->count());
    }

    public function test_ranking_puts_the_bigger_and_sooner_problem_first(): void
    {
        $this->costedProduct();
        $this->costedProduct('B0MADEUP02');
        $this->salesComplete();
        $this->stockForecast(self::ASIN, '2026-12-01', null, 20);
        $this->stockForecast('B0MADEUP02', '2026-12-12', null, 5);

        $this->evaluate();

        $ranked = Incident::orderByDesc('rank_score')->pluck('asin')->all();
        $this->assertSame([self::ASIN, 'B0MADEUP02'], $ranked);
        $this->assertGreaterThan(0, Incident::where('asin', 'B0MADEUP02')->value('rank_score'));
    }

    public function test_shadow_rules_email_nobody_and_a_rule_notifies_only_after_an_admin_switches_it_after_14_days(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $admin->assignRole('admin');
        $this->costedProduct();
        $this->salesComplete();
        $this->stockForecast(self::ASIN, '2026-12-05', null);
        $this->evaluate();

        $this->artisan('incidents:digest')->expectsOutputToContain('No email sent')->assertSuccessful();
        Notification::assertNothingSent();

        $rule = IncidentRule::where('rule_key', 'stock_out')->sole();
        $this->assertFalse($rule->canStartNotifying(ExceptionParams::current()));
        $rule->update(['shadow_started_at' => now()->subDays(15)]);
        $this->assertTrue($rule->canStartNotifying(ExceptionParams::current()));
        $rule->update(['notifying_since' => now()]);
        $this->evaluate();
        $this->assertFalse(Incident::sole()->in_shadow);

        $this->artisan('incidents:digest')->expectsOutputToContain('1 new, 0 worsened')->assertSuccessful();
        Notification::assertSentOnDemand(ControlCentreDigestNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === ['admin@example.test']);
        $this->assertNotNull(Incident::sole()->notified_at);

        // Unchanged: not sent again. Exposure up 25% or more: worsened.
        $this->assertSame(0, Digest::build()['new']->count() + Digest::build()['worsened']->count());
        DB::table('stock_forecast')->update(['avg_daily_sales' => 13]);
        $this->evaluate();
        $this->assertSame(1, Digest::build()['worsened']->count());
    }
}
