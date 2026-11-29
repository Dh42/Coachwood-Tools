<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\PoImport;
use App\Models\PoStatsSource;
use App\Models\Product;
use App\Models\WarehouseLocation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Read-only analytics dashboard over v_po_stats_source. Every aggregate is
 * computed in PHP from one fetched Collection rather than N separate DB
 * queries — the row counts here (a date-bounded slice of ~20k total rows)
 * are small enough that this is both simpler and portable (no MySQL-only
 * YEARWEEK()) than pushing every aggregation into SQL.
 */
class PoStatsController extends Controller
{
    private const PROVINCE_GRID = [
        'YT' => [1, 0], 'NT' => [2, 0], 'NU' => [4, 0],
        'BC' => [0, 1], 'AB' => [1, 1], 'SK' => [2, 1], 'MB' => [3, 1], 'ON' => [4, 1], 'QC' => [5, 1], 'NL' => [7, 1],
        'NB' => [5, 2], 'PE' => [6, 2],
        'NS' => [5, 3],
    ];

    public function index(Request $request): View
    {
        [$start, $end] = $this->range($request);
        $rows = $this->rows($start, $end);

        $importCount = PoImport::query()
            ->when($start, fn ($q) => $q->whereDate('imported_at', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('imported_at', '<=', $end))
            ->count();

        return view('tools.po-stats.index', [
            'start' => $start?->toDateString(),
            'end' => $end?->toDateString(),
            'kpis' => $this->buildKpis($rows, $importCount),
            // When the PO lines were last pulled from Amazon (Phase 1, daily).
            'updatedAt' => DB::table('amazon_po_lines')->max('pulled_at'),
            // Spec 12.5: fill rate and lost revenue only where accepted quantity is known; the rest is shown as unknown.
            'unconfirmedPoCount' => PoStatsSource::query()->where('has_confirmed_acceptance', false)
                ->when($start, fn ($q) => $q->whereDate('window_start', '>=', $start))
                ->when($end, fn ($q) => $q->whereDate('window_start', '<=', $end))
                ->distinct()->count('po_number'),
            'weekly' => $this->buildWeeklySeries($rows),
            'topLocations' => $this->buildTopLocations($rows),
            'topProducts' => $this->buildTopProducts($rows),
            'byProvince' => $this->buildProvinceGrid($rows),
            'lostRevenueBySku' => $this->buildLostRevenueBySku($rows),
            'skuRows' => $this->buildSkuRows($rows),
        ]);
    }

    /** The per-SKU table as CSV, for the same date range as the page. Numbers unformatted so they stay numeric in a spreadsheet. */
    public function exportCsv(Request $request): Response
    {
        [$start, $end] = $this->range($request);
        $num = fn (?float $v, int $decimals = 2) => $v === null ? '' : number_format($v, $decimals, '.', '');

        $handle = fopen('php://temp', 'w+');
        // escape: '' = plain RFC 4180 quoting (and no PHP 8.4 deprecation notice).
        $put = fn (array $row) => fputcsv($handle, $row, escape: '');
        $put(['SKU', 'ASIN', 'Title', 'POs', 'Units requested', 'Units accepted', 'Fill rate', '$ sent', 'PO unit cost', 'Amazon cost', 'Our COGS', 'Units short', 'Lost revenue']);
        foreach ($this->buildSkuRows($this->rows($start, $end)) as $r) {
            $put([
                $r['sku'], $r['asin'] ?? '', $r['title'] ?? '', $r['po_count'], $r['requested'], $r['accepted'], $num($r['fill_rate'], 4),
                $num($r['dollars_sent']), $num($r['po_unit_cost']), $num($r['amazon_cost']), $num($r['our_cogs']), $r['units_short'], $num($r['lost_revenue']),
            ]);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $name = 'po-stats-skus-'.($start?->toDateString() ?? 'all').'-to-'.($end?->toDateString() ?? 'all').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /**
     * No range params at all -> the default 90-day window. Params present
     * (even empty, from the "All time" preset explicitly clearing both
     * fields) -> use exactly what was given, so an absent bound is always a
     * deliberate choice, never a silent default. Both ends must be bounded
     * independently — window_start is a future-looking delivery date as
     * often as a past one, so a lower-bound-only filter would silently show
     * identical results for every preset (the exact bug this legacy tool
     * already hit once, per its own context.md).
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function range(Request $request): array
    {
        $hasRangeParams = $request->has('start') || $request->has('end');
        $start = $hasRangeParams
            ? ($request->filled('start') ? Carbon::parse($request->string('start'))->startOfDay() : null)
            : now()->subDays(90)->startOfDay();
        $end = $hasRangeParams
            ? ($request->filled('end') ? Carbon::parse($request->string('end'))->endOfDay() : null)
            : now()->endOfDay();

        if ($start && $end && $start->gt($end)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        return [$start, $end];
    }

    private function rows(?Carbon $start, ?Carbon $end): Collection
    {
        return PoStatsSource::query()
            ->where('has_confirmed_acceptance', true)
            ->when($start, fn ($q) => $q->whereDate('window_start', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('window_start', '<=', $end))
            ->get(['po_number', 'amazon_sku', 'asin', 'product_name', 'ship_to_location', 'window_start', 'requested_qty', 'accepted_qty', 'cost']);
    }

    private function buildKpis(Collection $rows, int $importCount): array
    {
        $unitsShort = $rows->sum(fn ($r) => max(0, $r->requested_qty - $r->accepted_qty));
        $lostRevenue = $rows->sum(fn ($r) => max(0, $r->requested_qty - $r->accepted_qty) * (float) $r->cost);

        return [
            'po_count' => $rows->pluck('po_number')->unique()->count(),
            'import_count' => $importCount,
            'units_accepted' => $rows->sum('accepted_qty'),
            'dollars_sent' => $rows->sum(fn ($r) => $r->accepted_qty * (float) $r->cost),
            'units_short' => $unitsShort,
            'lost_revenue' => $lostRevenue,
        ];
    }

    private function buildWeeklySeries(Collection $rows): array
    {
        return $rows->groupBy(fn ($r) => $r->window_start->startOfWeek(Carbon::MONDAY)->toDateString())
            ->sortKeys()
            ->map(fn ($week, $key) => [
                'week' => $key,
                'units' => $week->sum('accepted_qty'),
                'dollars' => round($week->sum(fn ($r) => $r->accepted_qty * (float) $r->cost), 2),
            ])
            ->values()
            ->all();
    }

    private function buildTopLocations(Collection $rows): array
    {
        $resolver = $this->shipToResolver();

        return $rows->groupBy('ship_to_location')
            ->map(function ($group, $shipTo) use ($resolver) {
                $location = $resolver($shipTo);

                return [
                    'label' => $location?->code ?? (string) $shipTo,
                    'province' => $location?->province,
                    'units' => $group->sum('accepted_qty'),
                ];
            })
            ->sortByDesc('units')
            ->take(10)
            ->values()
            ->all();
    }

    private function buildTopProducts(Collection $rows): array
    {
        return $rows->groupBy('amazon_sku')
            ->map(fn ($group, $sku) => [
                'sku' => $sku,
                'product_name' => $group->first()->product_name,
                'units' => $group->sum('accepted_qty'),
            ])
            ->sortByDesc('units')
            ->take(10)
            ->values()
            ->all();
    }

    private function buildProvinceGrid(Collection $rows): array
    {
        $resolver = $this->shipToResolver();

        $unitsByProvince = $rows->groupBy(fn ($r) => $resolver($r->ship_to_location)?->province)
            ->filter(fn ($group, $province) => $province !== null)
            ->map(fn ($group) => $group->sum('accepted_qty'));

        $max = max(1, $unitsByProvince->max() ?? 0);

        $grid = [];
        foreach (self::PROVINCE_GRID as $code => [$col, $row]) {
            $units = $unitsByProvince[$code] ?? 0;
            $grid[] = [
                'code' => $code,
                'col' => $col,
                'row' => $row,
                'units' => $units,
                'intensity' => $units > 0 ? round($units / $max, 2) : 0,
            ];
        }

        return $grid;
    }

    private function buildLostRevenueBySku(Collection $rows): array
    {
        return $rows->groupBy('amazon_sku')
            ->map(fn ($group, $sku) => [
                'sku' => $sku,
                'product_name' => $group->first()->product_name,
                'units_short' => $group->sum(fn ($r) => max(0, $r->requested_qty - $r->accepted_qty)),
                'lost_revenue' => round($group->sum(fn ($r) => max(0, $r->requested_qty - $r->accepted_qty) * (float) $r->cost), 2),
            ])
            ->filter(fn ($row) => $row['lost_revenue'] > 0)
            ->sortByDesc('lost_revenue')
            ->take(15)
            ->values()
            ->all();
    }

    /**
     * Every SKU in the range, most units accepted first. Title, Amazon cost
     * (products.cost, what Amazon pays us per unit) and our COGS come from
     * the product, matched by ASIN, falling back to the PO line's own name.
     * PO unit cost is what the POs actually priced it at, weighted by units
     * requested so a fully-rejected SKU still has one.
     */
    private function buildSkuRows(Collection $rows): array
    {
        $products = Product::query()->whereIn('asin', $rows->pluck('asin')->filter()->unique())->get(['asin', 'title', 'cost', 'cogs'])->keyBy('asin');

        return $rows->groupBy('amazon_sku')
            ->map(function ($group, $sku) use ($products) {
                $asin = $group->first()->asin;
                $product = $products[$asin] ?? null;
                $requested = (int) $group->sum('requested_qty');
                $accepted = (int) $group->sum('accepted_qty');
                $unitsShort = (int) $group->sum(fn ($r) => max(0, $r->requested_qty - $r->accepted_qty));

                return [
                    'sku' => (string) $sku,
                    'asin' => $asin,
                    'title' => $product?->title ?? $group->first()->product_name,
                    'po_count' => $group->pluck('po_number')->unique()->count(),
                    'requested' => $requested,
                    'accepted' => $accepted,
                    'fill_rate' => $requested > 0 ? (float) $accepted / $requested : null,
                    'dollars_sent' => round($group->sum(fn ($r) => $r->accepted_qty * (float) $r->cost), 2),
                    'po_unit_cost' => $requested > 0 ? $group->sum(fn ($r) => $r->requested_qty * (float) $r->cost) / $requested : null,
                    'amazon_cost' => $product?->cost !== null ? (float) $product->cost : null,
                    'our_cogs' => $product?->cogs !== null ? (float) $product->cogs : null,
                    'units_short' => $unitsShort,
                    'lost_revenue' => round($group->sum(fn ($r) => max(0, $r->requested_qty - $r->accepted_qty) * (float) $r->cost), 2),
                ];
            })
            ->sortByDesc('accepted')
            ->values()
            ->all();
    }

    /** Caches WarehouseLocation resolution per raw ship-to string — resolveShipTo() re-queries every call, and this runs across thousands of rows. Province doesn't vary between a code's bulk/non-bulk variant, so bulk=false is resolved once for all lookups. */
    private function shipToResolver(): \Closure
    {
        $cache = [];

        return function (?string $shipTo) use (&$cache) {
            $shipTo ??= '';
            if (! array_key_exists($shipTo, $cache)) {
                $cache[$shipTo] = WarehouseLocation::resolveShipTo($shipTo, false);
            }

            return $cache[$shipTo];
        };
    }
}
