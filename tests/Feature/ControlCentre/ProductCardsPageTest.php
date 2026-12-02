<?php

namespace Tests\Feature\ControlCentre;

use App\Models\CdqCheckConfigVersion;
use App\Models\CdqListingSnapshot;
use App\Models\CdqScore;
use App\Models\ControlCentreAiSummary;
use App\Models\FeedbackRawSnapshot;
use App\Models\FeedbackSnippet;
use App\Models\FeedbackTopic;
use App\Models\PoImport;
use App\Models\PoImportLine;
use App\Models\Product;
use App\Models\StockForecast;
use App\Models\Tool;
use App\Models\User;
use App\Models\VcPoLine;
use Database\Seeders\CdqCheckConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

/**
 * The Control Centre's product cards, ported from the old app's VcBirdseyeTest
 * (spec 11.5). Fixtures write this app's tables: weekly costs, traffic and
 * Subscribe & Save as amazon_asin_weekly_metrics rows, Amazon's forecast as
 * amazon_forecast_vintages. Every value is invented.
 */
class ProductCardsPageTest extends TestCase
{
    use RefreshDatabase, WeeklyCosts;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'control-centre')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    /** @param  array<string, mixed>  $values */
    private function metrics(string $asin, string $weekStart, string $weekEnd, array $values): void
    {
        DB::table('amazon_asin_weekly_metrics')->insert(['marketplace_id' => 'A2EUQ1WTGCTBG2', 'vendor_code' => 'ALL', 'asin' => $asin,
            'week_start' => $weekStart, 'week_end' => $weekEnd] + $values);
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.control-centre.index', ['tab' => 'products']))->assertForbidden();
    }

    public function test_index_shows_a_message_when_there_are_no_active_products(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSee('No active products yet.');
    }

    public function test_inactive_products_are_excluded(): void
    {
        Product::create(['asin' => 'B1INACTIVE', 'sku' => 'SKU', 'title' => 'Inactive Product', 'type' => 't', 'active' => false]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertDontSee('Inactive Product');
    }

    public function test_a_card_shows_stock_risk_revenue_and_the_below_cogs_flag_together(): void
    {
        Carbon::setTestNow('2026-08-25');

        $p = Product::create(['asin' => 'B1CARD', 'sku' => 'CARD-SKU', 'title' => 'Birdseye Card Product', 'type' => 't', 'active' => true, 'cogs' => 10.00]);

        StockForecast::create([
            'product_id' => $p->id, 'run_date' => today()->toDateString(), 'asin' => 'B1CARD', 'sku' => 'CARD-SKU',
            'avg_daily_sales' => 5, 'current_inventory_units' => 20, 'simple_days_of_stock' => 4.0, 'risk_status' => 'at_risk', 'created_at' => now(),
        ]);

        // A net-per-unit under $10 COGS: revenue 500 for 50 units shipped at cost 600 with no contra-COGS -> net_revenue = 600 - 0 = 600? use simple round numbers instead.
        $this->weeklyCost([
            'dedup_key' => 'k1', 'asin' => 'B1CARD', 'period_start' => today()->subWeeks(2)->toDateString(), 'period_end' => today()->toDateString(),
            'shipped_units' => 10, 'shipped_revenue' => 100, 'shipped_cogs' => 80, 'contra_cogs_raw' => 0, 'contra_cogs_per_unit' => 0,
            'effective_contra_cogs' => 0, 'currency' => 'CAD', 'pulled_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSee('Birdseye Card Product');
        $response->assertSee('At risk');
        // net_per_unit = (80 - 0) / 10 = $8.00, under the $10.00 COGS.
        $response->assertViewHas('cards', function ($cards) {
            $card = collect($cards)->firstWhere('product.asin', 'B1CARD');

            return $card !== null
                && $card['stock_risk']->risk_status === 'at_risk'
                && (float) $card['realized_price']['net_per_unit'] === 8.0
                && in_array('at_risk', $card['flags'], true)
                && in_array('below_cogs', $card['flags'], true);
        });

        Carbon::setTestNow();
    }

    public function test_a_card_shows_soroos_and_sell_through_from_traffic_data(): void
    {
        Carbon::setTestNow('2026-08-27');

        Product::create(['asin' => 'B1TRAFFIC', 'sku' => 'TRAFFIC-SKU', 'title' => 'Traffic Product', 'type' => 't', 'active' => true]);

        $this->metrics('B1TRAFFIC', today()->subDays(10)->toDateString(), today()->subDays(4)->toDateString(), [
            'glance_views' => 500, 'lost_featured_offer_pct' => 5.0, 'sourceable_roos_pct' => 2.5, 'sell_through_rate_pct' => 42.0, 'traffic_observed_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertViewHas('cards', function ($cards) {
            $card = collect($cards)->firstWhere('product.asin', 'B1TRAFFIC');

            return $card !== null
                && (float) $card['traffic']['avg_sourceable_roos_pct'] === 2.5
                && (float) $card['traffic']['avg_sell_through_rate_pct'] === 42.0;
        });

        Carbon::setTestNow();
    }

    public function test_a_card_shows_the_last_3_po_dates_with_same_day_locations_combined(): void
    {
        Product::create(['asin' => 'B1PO', 'sku' => 'PO-SKU', 'title' => 'PO History Product', 'type' => 't', 'active' => true]);

        // Oldest — should be excluded, only the 3 most recent dates show.
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-1', 'asin' => 'B1PO', 'order_date' => '2026-05-01', 'requested_quantity' => 100, 'pulled_at' => now()]);
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-2', 'asin' => 'B1PO', 'order_date' => '2026-06-01', 'requested_quantity' => 50, 'pulled_at' => now()]);
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-3', 'asin' => 'B1PO', 'order_date' => '2026-07-01', 'requested_quantity' => 20, 'pulled_at' => now()]);
        // Most recent date — two PO numbers to different locations, same day: must combine into ONE entry of 10+30=40.
        VcPoLine::create(['source' => 'api', 'po_number' => 'PO-4A', 'asin' => 'B1PO', 'order_date' => '2026-08-01', 'ship_to_location' => 'DC1', 'requested_quantity' => 10, 'status' => 'Closed', 'pulled_at' => now()]);
        VcPoLine::create(['source' => 'api', 'po_number' => 'PO-4B', 'asin' => 'B1PO', 'order_date' => '2026-08-01', 'ship_to_location' => 'DC2', 'requested_quantity' => 30, 'status' => 'New', 'pulled_at' => now()]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertViewHas('cards', function ($cards) {
            $card = collect($cards)->firstWhere('product.asin', 'B1PO');
            $dates = collect($card['last_po_dates']);

            return $card !== null
                && $dates->count() === 3
                // Most recent date: two api-sourced lines, neither ever run
                // through PO Checker — genuinely not yet confirmed, not a
                // real "confirmed 0".
                && $dates[0]['order_date']->toDateString() === '2026-08-01' && $dates[0]['units'] === 40
                && $dates[0]['any_confirmed'] === false
                // seed_csv lines carry a real (if unset, actually-zero)
                // accepted_quantity — trusted as-is per v_po_stats_source.
                && $dates[1]['order_date']->toDateString() === '2026-07-01' && $dates[1]['units'] === 20
                && $dates[1]['any_confirmed'] === true && $dates[1]['confirmed_units'] === 0
                && $dates[2]['order_date']->toDateString() === '2026-06-01' && $dates[2]['units'] === 50
                && $dates[2]['any_confirmed'] === true && $dates[2]['confirmed_units'] === 0;
        });
    }

    public function test_a_card_shows_the_po_checkers_own_confirmed_quantity_when_lower_than_what_was_ordered(): void
    {
        Product::create(['asin' => 'B2PO', 'sku' => 'PO-SKU-2', 'title' => 'Partially Confirmed Product', 'type' => 't', 'active' => true]);

        VcPoLine::create([
            'source' => 'api', 'po_number' => 'PO-9', 'asin' => 'B2PO', 'sku' => 'SKU-9',
            'order_date' => '2026-08-15', 'requested_quantity' => 100, 'pulled_at' => now(),
        ]);

        $import = PoImport::create(['imported_at' => now(), 'original_filename' => 'f.xls', 'is_bulk' => false, 'xls_blob' => 'x']);
        PoImportLine::create([
            'import_id' => $import->id, 'line_index' => 0, 'po_number' => 'PO-9', 'amazon_sku' => 'SKU-9',
            'requested_qty' => 100, 'accepted_qty' => 80, 'cost' => 1.5, 'is_caddy' => false,
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertViewHas('cards', function ($cards) {
            $card = collect($cards)->firstWhere('product.asin', 'B2PO');
            $po = collect($card['last_po_dates'])->first();

            // Amazon ordered 100; PO Checker recorded only 80 as actually
            // accepted — the card must show both, not just the ordered
            // figure the raw SP-API snapshot alone would supply.
            return $po['units'] === 100 && $po['any_confirmed'] === true && $po['confirmed_units'] === 80;
        });
        $response->assertSee('100');
        $response->assertSee('80');
    }

    public function test_a_card_shows_subscribe_and_save_metrics_with_growth_vs_4_weeks_prior(): void
    {
        Carbon::setTestNow('2026-08-27'); // a Thursday; the most recent Monday is 2026-08-24.

        Product::create(['asin' => 'B1SNS', 'sku' => 'SNS-SKU', 'title' => 'Subscribe Product', 'type' => 't', 'active' => true]);

        $this->metrics('B1SNS', '2026-07-27', '2026-08-02', [
            'active_subscriptions' => 700, 'subscription_units' => 20, 'subscription_revenue' => 500.00,
            'subscription_revenue_penetration_pct' => 15.0, 'subscription_not_delivered_oos_pct' => 0, 'subscription_oos_lost_revenue' => 0, 'subscriptions_observed_at' => now(),
        ]);
        $this->metrics('B1SNS', '2026-08-24', '2026-08-30', [
            'active_subscriptions' => 742, 'subscription_units' => 31, 'subscription_revenue' => 812.45,
            'subscription_revenue_penetration_pct' => 18.7, 'subscription_not_delivered_oos_pct' => 3.2, 'subscription_oos_lost_revenue' => 21.15, 'subscriptions_observed_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSee('Subscribe Product');
        $response->assertViewHas('cards', function ($cards) {
            $card = collect($cards)->firstWhere('product.asin', 'B1SNS');
            $rep = $card['replenishment'];

            return $card !== null
                && $rep['active_subscriptions'] === 742
                // (742 - 700) / 700 * 100
                && abs($rep['active_subscriptions_change_pct'] - 6.0) < 0.01
                && (float) $rep['revenue_penetration_pct'] === 18.7
                && (float) $rep['total_subscriptions_revenue_30d'] === 812.45; // only the latest week falls within the trailing-30-day window
        });

        Carbon::setTestNow();
    }

    public function test_replenishment_is_null_when_never_pulled(): void
    {
        Product::create(['asin' => 'B1NOSNS', 'sku' => 'NOSNS-SKU', 'title' => 'No Subscribe Data Product', 'type' => 't', 'active' => true]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSee('No Subscribe & Save data yet.');
        $response->assertViewHas('cards', function ($cards) {
            $card = collect($cards)->firstWhere('product.asin', 'B1NOSNS');

            return $card !== null && $card['replenishment'] === null;
        });
    }

    public function test_sentiment_attaches_the_top_topic_per_polarity_with_its_snippets(): void
    {
        $p = Product::create(['asin' => 'B1SENT', 'sku' => 'SENT-SKU', 'title' => 'Sentiment Product', 'type' => 't', 'active' => true]);

        $snapshot = FeedbackRawSnapshot::create([
            'snapshot_date' => today(), 'asin' => 'B1SENT', 'marketplace_id' => 'ATVPDKIKX0DER', 'source_catalog' => 'STANDARD', 'http_status' => 200, 'pulled_at' => now(),
        ]);

        $lowNeg = FeedbackTopic::create([
            'raw_snapshot_id' => $snapshot->id, 'snapshot_date' => today(), 'asin' => 'B1SENT', 'polarity' => 'negative', 'topic' => 'Minor issue',
            'number_of_mentions' => 2, 'occurrence_percentage' => 5.0,
        ]);
        $topNeg = FeedbackTopic::create([
            'raw_snapshot_id' => $snapshot->id, 'snapshot_date' => today(), 'asin' => 'B1SENT', 'polarity' => 'negative', 'topic' => 'Taste',
            'number_of_mentions' => 20, 'occurrence_percentage' => 25.0,
        ]);
        FeedbackSnippet::create(['topic_id' => $topNeg->id, 'snippet' => 'Tastes off to me.']);
        FeedbackSnippet::create(['topic_id' => $lowNeg->id, 'snippet' => 'Should not appear.']);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSeeInOrder(['Sentiment Product', 'Taste', 'Tastes off to me.']);
        $response->assertDontSee('Minor issue');
        $response->assertDontSee('Should not appear.');
    }

    public function test_cdq_grade_and_score_render_on_a_scored_products_card(): void
    {
        $this->seed(CdqCheckConfigSeeder::class);
        $version = CdqCheckConfigVersion::orderByDesc('effective_from')->first();

        Product::create(['asin' => 'B1CDQ', 'sku' => 'CDQ-SKU', 'title' => 'CDQ Scored Product', 'type' => 't', 'active' => true]);
        $snapshot = CdqListingSnapshot::create([
            'asin' => 'B1CDQ', 'marketplace_id' => 'A2EUQ1WTGCTBG2', 'content_hash' => hash('sha256', 'x'),
            'catalog_json' => ['images' => [['images' => []]]], 'attributes_json' => [], 'issues_checked_at' => now(), 'captured_at' => now(),
        ]);
        CdqScore::create([
            'snapshot_id' => $snapshot->id, 'check_config_version_id' => $version->id,
            'attr_score' => 10, 'text_score' => 10, 'image_score' => 10, 'aplus_score' => 10, 'consist_score' => 5,
            'total_score' => 45, 'grade' => 'D', 'scored_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSee('CDQ Scored Product');
        $response->assertSee('45.0');
        $response->assertSee('Poor CDQ score');
    }

    public function test_page_still_renders_when_cdq_has_never_been_seeded(): void
    {
        Product::create(['asin' => 'B1NOCDQ', 'sku' => 'NOCDQ-SKU', 'title' => 'Never CDQ Scored', 'type' => 't', 'active' => true]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSee('Never CDQ Scored');
        $response->assertSee('Not scored yet.');
    }

    /**
     * Regression test for a real reported bug: a stale Amazon forecast
     * generation (pulled well before "today") buckets its first partial
     * week(s) under a past/current month that's mostly already over —
     * showing that fragment as if it were a full month's forecast next to
     * genuinely full future months misrepresents it. Only current-month-
     * forward buckets should ever render.
     */
    public function test_a_stale_marketplace_forecast_generation_excludes_past_months(): void
    {
        Carbon::setTestNow('2026-09-01');

        Product::create(['asin' => 'B1STALE', 'sku' => 'STALE-SKU', 'title' => 'Stale Forecast Product', 'type' => 't', 'active' => true]);

        // generation_date well in the past — its first bucketed month
        // (August) is only a couple of partial weeks, not a real month.
        foreach (['2026-08-16' => 100, '2026-09-06' => 400, '2026-10-04' => 350] as $week => $mean) {
            DB::table('amazon_forecast_vintages')->insert([
                'generation_date' => '2026-08-16', 'asin' => 'B1STALE', 'target_week_start' => $week, 'target_week_end' => Carbon::parse($week)->addDays(6)->toDateString(),
                'selling_program' => 'RETAIL', 'revision_number' => 1, 'mean_units' => $mean, 'p70_units' => $mean, 'p80_units' => $mean, 'p90_units' => $mean,
                'pulled_at' => now(), 'payload_hash' => hash('sha256', $week),
            ]);
        }

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertViewHas('cards', function ($cards) {
            $card = collect($cards)->firstWhere('product.asin', 'B1STALE');
            $months = array_keys($card['forecasts']['marketplace_forecast']['monthly'] ?? []);

            return $card !== null && ! in_array('2026-08', $months, true) && in_array('2026-09', $months, true);
        });

        Carbon::setTestNow();
    }

    public function test_a_card_shows_its_ai_summary_when_one_exists(): void
    {
        Product::create(['asin' => 'B1SUMMARY', 'sku' => 'SUM-SKU', 'title' => 'Summarized Product', 'type' => 't', 'active' => true]);
        ControlCentreAiSummary::create([
            'asin' => 'B1SUMMARY', 'content_hash' => hash('sha256', 'x'), 'summary' => 'This product is selling steadily with no major risks.',
            'model' => 'test-model', 'generated_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSee('This product is selling steadily with no major risks.');
    }

    public function test_a_card_shows_a_placeholder_when_no_ai_summary_exists_yet(): void
    {
        Product::create(['asin' => 'B1NOSUMMARY', 'sku' => 'NOSUM-SKU', 'title' => 'Unsummarized Product', 'type' => 't', 'active' => true]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.control-centre.index', ['tab' => 'products']));

        $response->assertOk();
        $response->assertSee('No summary yet — generated nightly.');
    }
}
