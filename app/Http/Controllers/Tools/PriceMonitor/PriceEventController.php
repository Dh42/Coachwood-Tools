<?php

namespace App\Http\Controllers\Tools\PriceMonitor;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Pricing\Events\PriceEventSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Pricing Intelligence: the price events list and each product's price
 * timeline (Phase 2 plan, step 4). Read-only; nothing here fetches anything.
 */
class PriceEventController extends Controller
{
    public const SCOPES = ['ALL', 'ON', 'BC', 'AB', 'QC'];

    private const RANGES = ['30' => '30 days', '90' => '90 days', '365' => '1 year', 'all' => 'All time'];

    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), ['open', 'closed', 'all'], true) ? $request->query('status') : 'all';
        $scope = in_array($request->query('scope'), self::SCOPES, true) ? $request->query('scope') : 'ALL';
        $minDepth = max(0, min(90, (int) $request->query('min_depth', 0)));
        $alertsOnly = $request->boolean('alerts');
        $search = trim((string) $request->query('q', ''));

        $events = DB::table('price_events')
            ->join('products', 'products.id', '=', 'price_events.product_id')
            ->where('price_events.province_scope', $scope)
            ->when($status !== 'all', fn ($q) => $q->where('price_events.status', $status))
            ->when($minDepth > 0, fn ($q) => $q->where('price_events.depth_pct', '>=', $minDepth))
            ->when($alertsOnly, fn ($q) => $q->where('price_events.alert', true))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('products.title', 'like', "%{$search}%")->orWhere('products.asin', 'like', "%{$search}%")->orWhere('products.sku', 'like', "%{$search}%")))
            ->orderByDesc('price_events.first_new_observed_at')
            ->limit(500)
            ->get(['price_events.*', 'products.asin', 'products.sku', 'products.title']);

        return view('tools.pricing-intelligence.events', [
            'events' => $events,
            'filters' => compact('status', 'scope', 'minDepth', 'alertsOnly', 'search'),
            'scopes' => self::SCOPES,
            'lastRun' => DB::table('price_event_progress')->max('processed_at'),
            'openCount' => DB::table('price_events')->where('province_scope', 'ALL')->where('status', 'open')->count(),
        ]);
    }

    public function timeline(Request $request, Product $product): View
    {
        $range = array_key_exists((string) $request->query('range'), self::RANGES) ? (string) $request->query('range') : '90';
        $since = $range === 'all' ? '2000-01-01' : now()->subDays((int) $range)->toDateString();

        $points = DB::table('price_observations')
            ->where('product_id', $product->id)->where('status', 'ok')->where('seller', PriceEventSync::AMAZON)
            ->where('observed_at', '>=', $since)->orderBy('observed_at')
            ->get(['province_code', 'observed_at', 'price']);

        $events = DB::table('price_events')->where('product_id', $product->id)
            ->where(fn ($q) => $q->where('first_new_observed_at', '>=', $since)->orWhereNull('ended_at')->orWhere('ended_at', '>=', $since))
            ->orderByDesc('first_new_observed_at')->get();

        // Other sellers (step 5): the latest offers, and each seller over the range.
        $latestOffersAt = DB::table('offer_observations')->where('product_id', $product->id)->max('observed_at');
        $latestOffers = $latestOffersAt === null ? collect() : DB::table('offer_observations')
            ->where('product_id', $product->id)->where('observed_at', $latestOffersAt)->whereNotNull('seller_id')
            ->orderByDesc('is_buy_box_winner')->orderBy('price')->get();
        $sellers = DB::table('offer_observations')->where('product_id', $product->id)->where('observed_at', '>=', $since)->whereNotNull('seller_id')
            ->groupBy('seller_id', 'is_amazon')
            ->selectRaw('seller_id, is_amazon, count(*) as times_seen, min(price) as lowest, max(observed_at) as last_seen, sum(is_buy_box_winner) as buy_box_wins')
            ->orderByDesc('is_amazon')->orderBy('lowest')->get();

        $lastSeen = DB::table('price_observations')->where('product_id', $product->id)
            ->orderByDesc('observed_at')->first(['observed_at', 'status', 'seller', 'price']);

        return view('tools.pricing-intelligence.timeline', [
            'product' => $product,
            'range' => $range,
            'ranges' => self::RANGES,
            // One point per province per day (the day's last price): the old
            // app scans daily, and provinces in one scan differ by minutes.
            'days' => $points->map(fn ($r) => substr((string) $r->observed_at, 0, 10))->unique()->sort()->values(),
            'series' => $points->groupBy('province_code')->map(fn ($rows) => $rows->keyBy(fn ($r) => substr((string) $r->observed_at, 0, 10))->map(fn ($r) => (float) $r->price)),
            'bands' => $events->where('province_scope', 'ALL')->map(fn ($e) => [
                'from' => substr((string) $e->first_new_observed_at, 0, 10),
                'to' => substr((string) ($e->ended_at ?? $e->last_observed_at), 0, 10),
            ])->values(),
            // All-provinces events, plus a province's own only where no
            // all-provinces event started the same day (provinces usually move together).
            'events' => $events->reject(fn ($e) => $e->province_scope !== 'ALL' && $events->contains(
                fn ($all) => $all->province_scope === 'ALL' && substr((string) $all->first_new_observed_at, 0, 10) === substr((string) $e->first_new_observed_at, 0, 10)
            ))->values(),
            'lastSeen' => $lastSeen,
            'latestOffersAt' => $latestOffersAt,
            'latestOffers' => $latestOffers,
            'sellers' => $sellers,
        ]);
    }
}
