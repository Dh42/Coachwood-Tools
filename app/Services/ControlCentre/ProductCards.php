<?php

namespace App\Services\ControlCentre;

use App\Models\ControlCentreAiSummary;
use App\Models\FeedbackTopic;
use App\Models\GeoSalesCurrent;
use App\Models\NrpCostCurrent;
use App\Models\PoForecastRun;
use App\Models\PoStatsSource;
use App\Models\Product;
use App\Models\ScanRun;
use App\Models\StockForecast;
use App\Models\VcPoLineLatest;
use App\Services\Cdq\CdqReportService;
use App\Services\Feedback\FeedbackService;
use App\Services\Marketplace\MarketplaceForecastService;
use App\Services\Nrp\NrpService;
use App\Services\PurchaseOrders\PoForecastService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The Control Centre's per-product cards (spec 11.5), ported from the old
 * app's VcBirdseyeService. Nothing is computed afresh: each section reads
 * the table or service that owns it, batched across every product (a fixed
 * number of queries, never one per ASIN).
 *
 * Changes from the old app, all reading this app's tables:
 * - price: the latest scan's Amazon.ca observations with status ok (the old
 *   app's price_checks, not blocked)
 * - PO forecast: the latest live run, not a shadow one
 * - traffic and Subscribe & Save: amazon_asin_weekly_metrics (the old
 *   vc_traffic_current and vc_replenishment_current)
 * - AI summary: control_centre_ai_summaries
 */
class ProductCards
{
    public const FLAGS = ['at_risk', 'below_cogs', 'negative_sentiment', 'overstock', 'not_audited', 'poor_cdq_score'];

    public function __construct(
        private readonly FeedbackService $feedback,
        private readonly PoForecastService $poForecast,
        private readonly MarketplaceForecastService $marketplaceForecast,
        private readonly NrpService $nrp,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        $products = Product::active()->with('latestListingAudit')->orderBy('title')->get(['id', 'asin', 'sku', 'title', 'cogs']);
        $stockRisk = $this->stockRiskByAsin();
        $prices = $this->pricesByAsin();
        $sentiment = $this->sentimentByAsin();
        $forecasts = $this->forecastsByAsin();
        $realizedPrices = $this->realizedPricesByAsin();
        $revenue = $this->revenue30DaysByAsin();
        $provinceSales = $this->provinceSalesByAsin();
        $openPoUnits = $this->openPoUnitsByAsin();
        $traffic = $this->trafficByAsin();
        $lastPoDates = $this->lastPoDatesByAsin();
        $replenishment = $this->replenishmentByAsin();
        $cdq = CdqReportService::currentScoresByAsin();
        $aiSummaries = ControlCentreAiSummary::pluck('summary', 'asin');

        return $products->map(fn ($p) => [
            'product' => $p,
            'stock_risk' => $stockRisk[$p->asin] ?? null,
            'price' => $prices[$p->asin] ?? null,
            'sentiment' => $sentiment[$p->asin] ?? null,
            'forecasts' => $forecasts[$p->asin] ?? [],
            'realized_price' => $realizedPrices[$p->asin] ?? null,
            'revenue_30d' => $revenue[$p->asin] ?? null,
            'province_sales' => $provinceSales[$p->asin] ?? [],
            'open_po_units' => $openPoUnits[$p->asin] ?? 0,
            'listing_audit' => $p->latestListingAudit,
            'traffic' => $traffic[$p->asin] ?? null,
            'last_po_dates' => $lastPoDates[$p->asin] ?? [],
            'replenishment' => $replenishment[$p->asin] ?? null,
            'cdq' => $cdq[$p->asin] ?? null,
            'ai_summary' => $aiSummaries[$p->asin] ?? null,
        ])->all();
    }

    /** @return array<int, array<string, mixed>> all() with each card's flags */
    public function allWithFlags(): array
    {
        $cards = $this->all();
        foreach ($cards as &$card) {
            $card['flags'] = $this->flags($card);
        }
        unset($card);

        return $cards;
    }

    /**
     * A card's issue flags, each shown on its own (never blended into one
     * score), as in the old app.
     *
     * @param  array<string, mixed>  $card
     * @return list<string>
     */
    public function flags(array $card): array
    {
        $flags = [];
        if (($card['stock_risk']?->risk_status) === 'at_risk') {
            $flags[] = 'at_risk';
        }
        if ($card['listing_audit'] === null) {
            $flags[] = 'not_audited';
        }
        if ((int) ($card['sentiment']['negative_count'] ?? 0) > 0) {
            $flags[] = 'negative_sentiment';
        }
        $cogs = $card['product']->cogs;
        $netPerUnit = $card['realized_price']['net_per_unit'] ?? null;
        if ($cogs !== null && $netPerUnit !== null && (float) $netPerUnit < (float) $cogs) {
            $flags[] = 'below_cogs';
        }
        if ($card['forecasts']['po_forecast']['is_overstock_suppressed'] ?? false) {
            $flags[] = 'overstock';
        }
        if (in_array($card['cdq']['grade'] ?? null, ['D', 'U'], true)) {
            $flags[] = 'poor_cdq_score';
        }

        return $flags;
    }

    /** Stock on hand and risk from Stock Forecast's latest run. */
    private function stockRiskByAsin(): array
    {
        $latestRunDate = StockForecast::max('run_date');

        return $latestRunDate === null ? [] : StockForecast::where('run_date', $latestRunDate)->get()->keyBy('asin')->all();
    }

    /** Amazon.ca price on the latest scan, across provinces. */
    private function pricesByAsin(): array
    {
        $latestRun = ScanRun::orderByDesc('id')->first();
        if (! $latestRun) {
            return [];
        }

        return DB::table('price_observations')
            ->join('products', 'products.id', '=', 'price_observations.product_id')
            ->where('price_observations.scan_run_id', $latestRun->id)
            ->whereNotNull('price_observations.price')
            ->where('price_observations.status', 'ok')
            ->selectRaw('products.asin, AVG(price_observations.price) as avg_price, MIN(price_observations.price) as min_price, MAX(price_observations.price) as max_price')
            ->groupBy('products.asin')
            ->get()
            ->keyBy('asin')
            ->map(fn ($r) => [
                'avg_price' => (float) $r->avg_price,
                'min_price' => (float) $r->min_price,
                'max_price' => (float) $r->max_price,
                'has_spread' => (float) $r->min_price !== (float) $r->max_price,
            ])
            ->all();
    }

    /** US Product Reviews' latest summary with the top topic per polarity and its snippets. */
    private function sentimentByAsin(): array
    {
        $summary = collect($this->feedback->getLatestSummary())->keyBy('asin');
        if ($summary->isEmpty()) {
            return [];
        }

        $topByPolarityPerSnapshot = FeedbackTopic::whereIn('raw_snapshot_id', $summary->pluck('raw_snapshot_id')->unique()->values())
            ->with('snippets')
            ->get()
            ->groupBy('raw_snapshot_id')
            ->map(fn ($topics) => $topics->groupBy('polarity')->map(fn ($group) => $group->sortByDesc('occurrence_percentage')->first()));

        return $summary->map(function ($row) use ($topByPolarityPerSnapshot) {
            $topics = $topByPolarityPerSnapshot->get($row['raw_snapshot_id']);
            $row['top_positive_topic'] = $this->mapTopic($topics['positive'] ?? null);
            $row['top_negative_topic'] = $this->mapTopic($topics['negative'] ?? null);

            return $row;
        })->all();
    }

    private function mapTopic(?FeedbackTopic $topic): ?array
    {
        return $topic === null ? null : [
            'topic' => $topic->topic,
            'occurrence_percentage' => (float) $topic->occurrence_percentage,
            'number_of_mentions' => $topic->number_of_mentions,
            'snippets' => $topic->snippets->pluck('snippet')->all(),
        ];
    }

    /**
     * Both forecasts' next three months. Amazon's latest generation drops
     * months before the current one: a stale generation's first bucket is a
     * few days of a past month, not a month total.
     */
    private function forecastsByAsin(): array
    {
        $out = [];
        $latestRun = PoForecastRun::live()->with('results')->orderByDesc('run_at')->orderByDesc('id')->first();
        if ($latestRun) {
            foreach ($latestRun->results as $result) {
                $out[$result->asin]['po_forecast'] = [
                    'monthly' => array_slice($this->poForecast->bucketEventsByMonth($result->algorithmic_events_json ?? []), 0, 3, true),
                    'is_overstock_suppressed' => (bool) $result->is_overstock_suppressed,
                ];
            }
        }

        $latestGeneration = $this->marketplaceForecast->getLatestAmazonGeneration();
        if ($latestGeneration !== null) {
            $currentMonth = Carbon::today()->startOfMonth()->format('Y-m');
            foreach ($this->marketplaceForecast->getAmazonMonthlyMeanByAsin($latestGeneration) as $asin => $monthly) {
                $currentAndFuture = array_filter($monthly, fn ($month) => $month >= $currentMonth, ARRAY_FILTER_USE_KEY);
                $out[$asin]['marketplace_forecast'] = ['monthly' => array_slice($currentAndFuture, 0, 3, true)];
            }
        }

        return $out;
    }

    /** Net Realized Price, the last 13 weeks against the 13 before. */
    private function realizedPricesByAsin(): array
    {
        $periodEnd = Carbon::today();
        $periodStart = $periodEnd->copy()->subWeeks(13);
        $priorEnd = $periodStart->copy()->subDay();
        $priorStart = $priorEnd->copy()->subWeeks(13);

        $current = collect($this->nrp->getResidualByAsin($periodStart->toDateString(), $periodEnd->toDateString()))->keyBy('asin');
        $prior = collect($this->nrp->getResidualByAsin($priorStart->toDateString(), $priorEnd->toDateString()))->keyBy('asin');

        return $current->map(function ($row) use ($prior) {
            $priorRow = $prior->get($row['asin']);
            $row['prior_net_per_unit'] = $priorRow['net_per_unit'] ?? null;
            $row['prior_revenue'] = $priorRow['revenue'] ?? null;
            $row['net_per_unit_change_pct'] = ($priorRow && ($priorRow['net_per_unit'] ?? 0) > 0 && $row['net_per_unit'] !== null)
                ? ($row['net_per_unit'] - $priorRow['net_per_unit']) / $priorRow['net_per_unit'] * 100 : null;
            $row['revenue_change_pct'] = ($priorRow && ($priorRow['revenue'] ?? 0) > 0)
                ? ($row['revenue'] - $priorRow['revenue']) / $priorRow['revenue'] * 100 : null;

            return $row;
        })->all();
    }

    /** Shipped revenue over the last 30 days (weeks starting in them). */
    private function revenue30DaysByAsin(): array
    {
        return NrpCostCurrent::where('period_start', '>=', Carbon::today()->subDays(30)->toDateString())
            ->selectRaw('asin, SUM(shipped_revenue) as revenue')->groupBy('asin')->get()
            ->pluck('revenue', 'asin')->map(fn ($v) => (float) $v)->all();
    }

    /** Units by province over the last 13 weeks against the 13 before, most units first. */
    private function provinceSalesByAsin(): array
    {
        $periodEnd = Carbon::today();
        $periodStart = $periodEnd->copy()->subWeeks(13);
        $priorEnd = $periodStart->copy()->subDay();
        $priorStart = $priorEnd->copy()->subWeeks(13);

        $fetch = fn (Carbon $start, Carbon $end) => GeoSalesCurrent::where('grain', 'country_province')
            ->whereBetween('period_start', [$start->toDateString(), $end->toDateString()])
            ->whereNotNull('ship_to_province_code')
            ->selectRaw('asin, ship_to_province_code as province_code, SUM(units) as units')
            ->groupBy('asin', 'ship_to_province_code')->get()->groupBy('asin')
            ->map(fn ($rows) => $rows->pluck('units', 'province_code')->map(fn ($u) => (int) $u));

        $current = $fetch($periodStart, $periodEnd);
        $prior = $fetch($priorStart, $priorEnd);

        $byAsin = [];
        foreach ($current as $asin => $provinces) {
            $rows = [];
            foreach ($provinces as $code => $units) {
                $priorUnits = $prior->get($asin)?->get($code);
                $rows[] = [
                    'province_code' => $code, 'units' => $units, 'prior_units' => $priorUnits,
                    'change_pct' => ($priorUnits !== null && $priorUnits > 0) ? ($units - $priorUnits) / $priorUnits * 100 : null,
                ];
            }
            usort($rows, fn ($a, $b) => $b['units'] <=> $a['units']);
            $byAsin[$asin] = $rows;
        }

        return $byAsin;
    }

    /** Units still open on every PO that isn't closed. */
    private function openPoUnitsByAsin(): array
    {
        return VcPoLineLatest::where('status', '!=', 'Closed')->selectRaw('asin, SUM(remaining_quantity) as units')->groupBy('asin')->get()
            ->pluck('units', 'asin')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * The last three order dates, ordered and confirmed units summed by date
     * (same-day POs to different locations are one ordering event). Confirmed
     * counts only where acceptance is known; with none, the card shows a dash.
     */
    private function lastPoDatesByAsin(): array
    {
        $rows = PoStatsSource::whereNotNull('order_date')
            ->selectRaw('asin, order_date, SUM(requested_qty) as units, SUM(CASE WHEN has_confirmed_acceptance THEN accepted_qty ELSE 0 END) as confirmed_units, MAX(has_confirmed_acceptance) as any_confirmed')
            ->groupBy('asin', 'order_date')->orderByDesc('order_date')->get();

        return $rows->groupBy('asin')
            ->map(fn ($group) => $group->take(3)->map(fn ($row) => [
                'order_date' => Carbon::parse($row->order_date),
                'units' => (int) $row->units,
                'confirmed_units' => (int) $row->confirmed_units,
                'any_confirmed' => (bool) $row->any_confirmed,
            ])->values()->all())
            ->all();
    }

    /** Glance views, lost Buy Box, SoROOS and sell-through over the last 30 days. */
    private function trafficByAsin(): array
    {
        return DB::table('amazon_asin_weekly_metrics')->where('vendor_code', 'ALL')->where('week_start', '>=', Carbon::today()->subDays(30)->toDateString())
            ->whereNotNull('traffic_observed_at')
            ->selectRaw('asin, SUM(glance_views) as glance_views, AVG(lost_featured_offer_pct) as avg_lost_featured_offer_pct, AVG(sourceable_roos_pct) as avg_sourceable_roos_pct, AVG(sell_through_rate_pct) as avg_sell_through_rate_pct')
            ->groupBy('asin')->get()->keyBy('asin')
            ->map(fn ($r) => [
                'glance_views' => (int) $r->glance_views,
                'avg_lost_featured_offer_pct' => $r->avg_lost_featured_offer_pct !== null ? (float) $r->avg_lost_featured_offer_pct : null,
                'avg_sourceable_roos_pct' => $r->avg_sourceable_roos_pct !== null ? (float) $r->avg_sourceable_roos_pct : null,
                'avg_sell_through_rate_pct' => $r->avg_sell_through_rate_pct !== null ? (float) $r->avg_sell_through_rate_pct : null,
            ])->all();
    }

    /**
     * Subscribe & Save. Active subscriptions is a count at the end of the
     * latest week, never summed; revenue, units and lost-to-out-of-stock are
     * summed over the weeks starting in the last 30 days.
     */
    private function replenishmentByAsin(): array
    {
        $weeksByAsin = DB::table('amazon_asin_weekly_metrics')->where('vendor_code', 'ALL')->whereNotNull('subscriptions_observed_at')
            ->where('week_start', '>=', Carbon::today()->subWeeks(10)->toDateString())->orderByDesc('week_start')
            ->get(['asin', 'week_start', 'week_end', 'active_subscriptions', 'subscription_units', 'subscription_revenue', 'subscription_revenue_penetration_pct', 'subscription_oos_lost_revenue'])
            ->groupBy('asin');
        $cutoff = Carbon::today()->subDays(30)->toDateString();

        return $weeksByAsin->map(function ($weeks) use ($cutoff) {
            $latest = $weeks->first();
            $fourBefore = Carbon::parse($latest->week_start)->subWeeks(4)->toDateString();
            $prior = $weeks->first(fn ($w) => substr((string) $w->week_start, 0, 10) <= $fourBefore);
            $trailing = $weeks->filter(fn ($w) => substr((string) $w->week_start, 0, 10) >= $cutoff);

            return [
                'active_subscriptions' => $latest->active_subscriptions !== null ? (int) $latest->active_subscriptions : null,
                'active_subscriptions_change_pct' => ($prior && $prior->active_subscriptions > 0 && $latest->active_subscriptions !== null)
                    ? ($latest->active_subscriptions - $prior->active_subscriptions) / $prior->active_subscriptions * 100 : null,
                'revenue_penetration_pct' => $latest->subscription_revenue_penetration_pct !== null ? (float) $latest->subscription_revenue_penetration_pct : null,
                'total_subscriptions_revenue_30d' => (float) $trailing->sum('subscription_revenue'),
                'shipped_subscription_units_30d' => (int) $trailing->sum('subscription_units'),
                'lost_revenue_due_to_oos_30d' => (float) $trailing->sum('subscription_oos_lost_revenue'),
                'period_end' => Carbon::parse($latest->week_end),
            ];
        })->all();
    }
}
