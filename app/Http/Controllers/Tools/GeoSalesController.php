<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Geo\GeoSalesService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Geo Sales Intelligence — regional Amazon.ca sell-through, availability-
 * adjusted against the existing Price Monitor. Standalone tool; the only
 * coupling with anything else is the seasonality feed consumed by
 * Marketplace Forecast's Sales-Out tab (GeoSalesService::getCurrentMonthSeasonality()).
 */
class GeoSalesController extends Controller
{
    private const MIN_UNITS_FLOOR = 100;

    private const GROWTH_WINDOW_WEEKS = 13;

    private const PROVINCE_GRID = [
        'YT' => [1, 0], 'NT' => [2, 0], 'NU' => [4, 0],
        'BC' => [0, 1], 'AB' => [1, 1], 'SK' => [2, 1], 'MB' => [3, 1], 'ON' => [4, 1], 'QC' => [5, 1], 'NL' => [7, 1],
        'NB' => [5, 2], 'PE' => [6, 2],
        'NS' => [5, 3],
    ];

    private const PROVINCE_NAMES = [
        'BC' => 'British Columbia', 'AB' => 'Alberta', 'SK' => 'Saskatchewan', 'MB' => 'Manitoba',
        'ON' => 'Ontario', 'QC' => 'Quebec', 'NB' => 'New Brunswick', 'PE' => 'Prince Edward Island',
        'NS' => 'Nova Scotia', 'NL' => 'Newfoundland and Labrador',
        'YT' => 'Yukon', 'NT' => 'Northwest Territories', 'NU' => 'Nunavut',
    ];

    public function __construct(protected GeoSalesService $service) {}

    public function index(Request $request): View
    {
        $requestedTab = $request->string('tab', 'regional')->value();
        $tab = in_array($requestedTab, ['regional', 'sku', 'city'], true) ? $requestedTab : 'regional';
        $rangeWeeks = in_array($request->integer('weeks', 13), [13, 26, 52], true) ? $request->integer('weeks', 13) : 13;
        $periodEnd = now()->toDateString();
        $periodStart = now()->subWeeks($rangeWeeks)->toDateString();

        // geo_sales_current, not the snapshots: the old app's current rows are
        // copied here, its snapshots are not.
        $hasAnyData = DB::table('geo_sales_current')->exists();
        $dataRange = $hasAnyData ? DB::table('geo_sales_current')->selectRaw('MIN(period_start) as mn, MAX(period_end) as mx, MAX(pulled_at) as pulled')->first() : null;

        return view('tools.geo-sales.index', array_merge(
            [
                'tab' => $tab, 'rangeWeeks' => $rangeWeeks, 'hasAnyData' => $hasAnyData, 'dataRange' => $dataRange,
                'minUnitsFloor' => self::MIN_UNITS_FLOOR, 'growthWindowWeeks' => self::GROWTH_WINDOW_WEEKS,
            ],
            match ($tab) {
                'regional' => $this->regionalViewData($periodStart, $periodEnd),
                'sku' => $this->skuViewData($request),
                'city' => $this->cityViewData($request),
            }
        ));
    }

    private function regionalViewData(string $start, string $end): array
    {
        $provinces = $this->service->getProvincePerformance($start, $end);
        $byProvince = collect($provinces)->keyBy('province_code');
        $allGrowth = $this->service->getAllProvincesTrailingGrowth(self::GROWTH_WINDOW_WEEKS, self::MIN_UNITS_FLOOR);
        $allAvailability = $this->service->getAllProvincesAvailability();

        $cells = [];
        $maxIndex = collect($provinces)->max('index_vs_population') ?? 0;
        foreach (self::PROVINCE_GRID as $code => [$col, $row]) {
            $p = $byProvince->get($code);
            $index = $p['index_vs_population'] ?? null;
            $diff = $index !== null ? $index - 100 : null;
            $intensity = $diff !== null ? min(1, abs($diff) / 80) : 0;
            $cells[] = [
                'code' => $code, 'name' => self::PROVINCE_NAMES[$code] ?? $code, 'col' => $col, 'row' => $row,
                'units' => $p['units'] ?? 0, 'index' => $index,
                'color' => $diff !== null && $diff < 0 ? 'danger' : 'primary',
                'intensity' => $p && $p['units'] > 0 ? max(0.15, round(0.2 + 0.8 * $intensity, 2)) : 0.08,
            ];
        }

        $rows = [];
        foreach ($provinces as $p) {
            $growth = $allGrowth[$p['province_code']] ?? ['current_units' => 0, 'prior_units' => 0, 'growth_pct' => null, 'below_volume_floor' => true, 'window_weeks' => self::GROWTH_WINDOW_WEEKS];
            $availability = $allAvailability[$p['province_code']] ?? null;
            $rows[] = $p + [
                'name' => self::PROVINCE_NAMES[$p['province_code']] ?? $p['province_code'],
                'growth' => $growth,
                'availability' => $availability,
                'classification' => $this->service->classifyRegion($p['index_vs_population'], $availability),
            ];
        }

        return ['cells' => $cells, 'rows' => $rows, 'revenueCurrency' => $provinces[0]['revenue_currency'] ?? null];
    }

    private function skuViewData(Request $request): array
    {
        $provinceOptions = DB::table('geo_province_lookup')->whereNotNull('province_code')->distinct()->orderBy('province_code')->pluck('province_code');
        $selectedProvince = $request->string('province', $provinceOptions->first() ?? '')->value();

        $start52 = now()->subWeeks(52)->toDateString();
        $end = now()->toDateString();

        $products = Product::all()->keyBy('asin');

        $nationalByAsin = DB::table('geo_sales_current')->where('grain', 'country_province')
            ->whereBetween('period_start', [$start52, $end])
            ->groupBy('asin')->selectRaw('asin, SUM(units) as units')->pluck('units', 'asin');
        $nationalTotal = $nationalByAsin->sum();

        $provinceByAsin = DB::table('geo_sales_current')->where('grain', 'country_province')
            ->where('ship_to_province_code', $selectedProvince)
            ->whereBetween('period_start', [$start52, $end])
            ->groupBy('asin')->selectRaw('asin, SUM(units) as units')->pluck('units', 'asin');
        $provinceTotal = $provinceByAsin->sum();

        $rows = [];
        foreach ($provinceByAsin as $asin => $units) {
            $units = (int) $units;
            if ($units < self::MIN_UNITS_FLOOR) {
                continue;
            }
            $nationalUnits = (int) ($nationalByAsin[$asin] ?? 0);
            $provinceShare = $provinceTotal > 0 ? $units / $provinceTotal : null;
            $nationalShare = $nationalTotal > 0 ? $nationalUnits / $nationalTotal : null;
            $index = ($provinceShare !== null && $nationalShare !== null && $nationalShare > 0) ? round($provinceShare / $nationalShare * 100) : null;
            $p = $products[$asin] ?? null;
            $rows[] = ['asin' => $asin, 'sku' => $p?->sku, 'title' => $p?->title, 'units_in_province' => $units, 'index_vs_national' => $index];
        }
        usort($rows, fn ($a, $b) => ($b['index_vs_national'] ?? -1) <=> ($a['index_vs_national'] ?? -1));

        return ['provinceOptions' => $provinceOptions, 'selectedProvince' => $selectedProvince, 'skuRows' => $rows];
    }

    /**
     * Top cities within a chosen province, province_city grain. Deliberately
     * *not* framed as "index vs. national" like the SKU tab — a city only
     * ever exists inside one province (unlike an ASIN, which is sold
     * everywhere), so there's no clean national baseline to index against.
     * Share of the selected province's own total is the honest metric here.
     */
    private function cityViewData(Request $request): array
    {
        $provinceOptions = DB::table('geo_province_lookup')->whereNotNull('province_code')->distinct()->orderBy('province_code')->pluck('province_code');
        $selectedProvince = $request->string('province', $provinceOptions->first() ?? '')->value();

        $start52 = now()->subWeeks(52)->toDateString();
        $end = now()->toDateString();

        $cityTotals = DB::table('geo_sales_current')->where('grain', 'province_city')
            ->where('ship_to_province_code', $selectedProvince)
            ->whereNotNull('ship_to_city_normalized')
            ->whereBetween('period_start', [$start52, $end])
            ->groupBy('ship_to_city_normalized')
            ->selectRaw('ship_to_city_normalized as city, SUM(units) as units, SUM(revenue_amount) as revenue')
            ->get();

        $provinceTotal = (int) $cityTotals->sum('units');
        $currency = $this->service->revenueCurrency('province_city', $start52, $end, $selectedProvince);

        $rows = [];
        foreach ($cityTotals as $c) {
            $units = (int) $c->units;
            if ($units < self::MIN_UNITS_FLOOR) {
                continue;
            }
            $rows[] = [
                'city' => $c->city,
                'units' => $units,
                'revenue' => $c->revenue !== null && $currency !== 'mixed' ? (float) $c->revenue : null,
                'share_of_province' => $provinceTotal > 0 ? round($units / $provinceTotal * 100, 1) : null,
            ];
        }
        usort($rows, fn ($a, $b) => $b['units'] <=> $a['units']);

        return ['provinceOptions' => $provinceOptions, 'selectedProvince' => $selectedProvince, 'cityRows' => $rows, 'provinceTotal' => $provinceTotal, 'revenueCurrency' => $currency];
    }
}
