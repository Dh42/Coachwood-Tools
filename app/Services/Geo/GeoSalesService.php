<?php

namespace App\Services\Geo;

use App\Models\GeoBackfillState;
use App\Models\GeoCityLookup;
use App\Models\GeoProvinceLookup;
use App\Models\GeoSeasonalityIndex;
use App\Services\Amazon\SpApiClient;
use App\Services\AmazonListings\ListingChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Geo Sales Intelligence — regional Amazon.ca sell-through from the SP-API
 * Data Kiosk (GraphQL async submit/poll/download — a genuinely different
 * endpoint family from the Reports API used elsewhere in this project),
 * overlaid with the existing Price Monitor's per-province availability.
 * Standalone tool — own geo_ tables — the only coupling with other tools
 * is the regional seasonality feed into Marketplace Forecast's Sales-Out
 * tab (getCurrentMonthSeasonality()). Canada-only: confirmed live in the
 * legacy build that US Seller Central's Data Kiosk dataset has no
 * geographic groupBy fields at all.
 *
 * Ported function-for-function from the legacy geo_sales_lib.php. Every
 * live-verified fact recorded there (rows are near order-grain, hence the
 * mandatory volume floor everywhere below; FSA is a genuine 3-character
 * Amazon aggregation, not a truncation bug; historical depth is ~19+
 * months) is load-bearing here, not incidental.
 */
class GeoSalesService
{
    private const GRAIN_FIELDS = [
        'country_province' => ['asin', 'shipToCountryCode', 'shipToStateOrProvince'],
        'province_city' => ['asin', 'shipToCountryCode', 'shipToStateOrProvince', 'shipToCity'],
        'fsa' => ['asin', 'shipToCountryCode', 'shipToStateOrProvince', 'shipToCity', 'shipToZipCode'],
    ];

    private array $provinceCache = [];

    private array $cityCache = [];

    public function __construct(private SpApiClient $client) {}

    /**
     * Found issue 45: `currencyCode: "CAD"` is required. Without it Data
     * Kiosk returns every amount in USD (as Net Realized Price found), and
     * the old app stored and showed US dollars as plain "$" for every row.
     */
    public function buildQuery(string $grain, string $startDate, string $endDate): string
    {
        $fields = self::GRAIN_FIELDS[$grain] ?? null;
        if ($fields === null) {
            throw new InvalidArgumentException("Unknown grain: {$grain}");
        }
        $fieldsStr = implode("\n          ", $fields);

        return <<<GQL
        query GeoSalesQuery {
          analytics_vendorAnalytics_2024_09_30 {
            manufacturingView(
              aggregateBy: WEEK
              currencyCode: "CAD"
              endDate: "{$endDate}"
              startDate: "{$startDate}"
            ) {
              startDate
              endDate
              metrics {
                groupByKey {
                  {$fieldsStr}
                }
                metrics {
                  shippedOrders {
                    shippedUnitsWithRevenue {
                      value { amount currencyCode }
                      units
                    }
                  }
                }
              }
            }
          }
        }
        GQL;
    }

    /** Orchestrates one full grain+date-range pull: build, submit, poll, download, ingest. */
    public function runGrainPull(string $grain, string $startDate, string $endDate): array
    {
        $gql = $this->buildQuery($grain, $startDate, $endDate);
        $queryHash = hash('sha256', $gql);

        $queryId = $this->client->submitDataKioskQuery($gql, ListingChannel::Vendor);
        $result = $this->client->pollDataKioskQuery($queryId, ListingChannel::Vendor);

        if (($result['body']['processingStatus'] ?? null) !== 'DONE') {
            throw new RuntimeException('Query ended in status '.($result['body']['processingStatus'] ?? 'unknown').': '.json_encode($result));
        }
        $docId = $result['body']['dataDocumentId'] ?? null;
        if ($docId === null) {
            throw new RuntimeException('Query DONE but no dataDocumentId.');
        }

        $jsonl = $this->client->downloadDataKioskDocument($docId, ListingChannel::Vendor);
        $inserted = $this->ingestJsonl($jsonl, $grain, $queryHash);

        return ['query_id' => $queryId, 'inserted' => $inserted, 'start' => $startDate, 'end' => $endDate];
    }

    /**
     * Parses a JSONL document (one line per week, each line's `metrics`
     * array holding every group-by combination for that week) line by
     * line rather than decoding the whole document as one JSON array —
     * both because it IS JSONL, and to keep memory bounded as documents
     * grow (province+city grain over a wide date range produces
     * meaningfully more rows than country+province). Batched insert,
     * 500/chunk — the same remote-DB round-trip lesson learned earlier in
     * this project.
     */
    public function ingestJsonl(string $jsonl, string $grain, string $queryHash): int
    {
        $pulledAt = now();
        $batch = [];
        $batchSize = 500;
        $inserted = 0;

        $flush = function () use (&$batch, &$inserted) {
            if (empty($batch)) {
                return;
            }
            $inserted += DB::table('geo_sales_snapshots')->insertOrIgnore($batch);
            $batch = [];
        };

        foreach (explode("\n", $jsonl) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $week = json_decode($line, true);
            if (! isset($week['metrics']) || ! is_array($week['metrics'])) {
                continue;
            }

            foreach ($week['metrics'] as $m) {
                $key = $m['groupByKey'] ?? [];
                $asin = $key['asin'] ?? null;
                if (! $asin) {
                    continue;
                }

                $provinceRaw = $key['shipToStateOrProvince'] ?? null;
                $provinceCode = $this->normalizeProvince($provinceRaw);
                $cityRaw = $key['shipToCity'] ?? null;
                $cityNormalized = $this->normalizeCity($cityRaw, $provinceCode);
                $fsaRaw = isset($key['shipToZipCode']) ? trim((string) $key['shipToZipCode']) : null;

                $shipped = $m['metrics']['shippedOrders']['shippedUnitsWithRevenue'] ?? null;
                $units = (int) ($shipped['units'] ?? 0);
                $amount = isset($shipped['value']['amount']) ? (float) $shipped['value']['amount'] : null;
                $currency = $shipped['value']['currencyCode'] ?? null;

                $batch[] = [
                    'grain' => $grain, 'source_view' => 'manufacturingView', 'schema_version' => '2024_09_30',
                    'query_hash' => $queryHash, 'asin' => $asin,
                    'ship_to_country_code' => $key['shipToCountryCode'] ?? null,
                    'ship_to_province_raw' => $provinceRaw, 'ship_to_province_code' => $provinceCode,
                    'ship_to_city_raw' => $cityRaw, 'ship_to_city_normalized' => $cityNormalized,
                    'ship_to_fsa_raw' => $fsaRaw,
                    'ship_to_fsa_valid' => $fsaRaw !== null ? $this->validateFsaStructure($fsaRaw) : null,
                    'period_start' => $week['startDate'], 'period_end' => $week['endDate'],
                    'units' => $units, 'revenue_amount' => $amount, 'revenue_currency' => $currency,
                    'pulled_at' => $pulledAt,
                ];
                if (count($batch) >= $batchSize) {
                    $flush();
                }
            }
        }
        $flush();

        return $inserted;
    }

    /** Structural FSA check (Letter-Digit-Letter) — not a full Canada Post registry match, but enough to flag garbage. */
    public function validateFsaStructure(?string $raw): bool
    {
        if ($raw === null) {
            return false;
        }

        return (bool) preg_match('/^[A-Za-z]\d[A-Za-z]$/', trim($raw));
    }

    /** Normalizes a raw province value (either "ONTARIO" or "ON" — confirmed live Amazon returns both forms) to its 2-letter code. */
    public function normalizeProvince(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $key = strtoupper(trim($raw));
        if (array_key_exists($key, $this->provinceCache)) {
            return $this->provinceCache[$key];
        }

        return $this->provinceCache[$key] = GeoProvinceLookup::where('province_name_raw', $key)->value('province_code');
    }

    /** Normalizes a raw city value, auto-registering an unseen (province, city) pair with a title-cased default — editable later, never silently dropped. */
    public function normalizeCity(?string $raw, ?string $provinceCode): ?string
    {
        if ($raw === null || trim($raw) === '' || $provinceCode === null) {
            return null;
        }
        $rawTrimmed = trim($raw);
        $key = $provinceCode.'|'.$rawTrimmed;
        if (array_key_exists($key, $this->cityCache)) {
            return $this->cityCache[$key];
        }

        $existing = GeoCityLookup::where('province_code', $provinceCode)->where('city_raw', $rawTrimmed)->value('city_normalized');
        if ($existing !== null) {
            return $this->cityCache[$key] = $existing;
        }

        $default = mb_convert_case(mb_strtolower($rawTrimmed), MB_CASE_TITLE);
        DB::table('geo_city_lookup')->insertOrIgnore(['province_code' => $provinceCode, 'city_raw' => $rawTrimmed, 'city_normalized' => $default]);

        return $this->cityCache[$key] = $default;
    }

    /**
     * Rebuilds geo_sales_current from geo_sales_snapshots — NOT a live
     * self-join or window-function read. Legacy confirmed live that both
     * had real problems at this row count: a self-join hit a MariaDB
     * derived-table-merge optimizer bug that silently dropped matching
     * rows under an outer range filter, and a window-function read cost
     * 5-10+ seconds per call — unusable reused across a 13-province loop.
     * Materializing once after ingestion and reading a plain indexed
     * table on every page view is the right trade.
     *
     * Joining on a plain-equality dedup key (not a NULL-safe comparison
     * across the raw nullable columns) is also deliberate — legacy found
     * that version pathologically slow (a query touching ~66K rows never
     * returned within 120s).
     *
     * The dedup key is computed in PHP (plain `hash('sha256', ...)`)
     * rather than via SQL (`SHA2`/`CONCAT_WS`, both MySQL-only) so this
     * runs identically on MySQL/MariaDB (production) and SQLite (the test
     * suite) — one computation, not two SQL dialects to keep in sync.
     * Read via chunkById() to bound memory. Dedup keys never span different
     * period_start weeks, so the "latest pulled_at wins" accumulator is
     * scoped to one period_start at a time (refreshPeriod()) rather than
     * held for the whole grain at once — a real OOM hit in production
     * confirmed the whole-grain accumulator doesn't scale to a full
     * multi-year geo:backfill run (province_city especially, given city
     * cardinality), even though it's fine for geo:snapshot's usual
     * trailing-few-weeks call.
     */
    public function refreshCurrentTable(?string $grain = null): int
    {
        $periods = DB::table('geo_sales_snapshots')
            ->when($grain !== null, fn ($q) => $q->where('grain', $grain))
            ->select('grain', 'period_start')
            ->distinct()
            ->get();

        $affected = 0;
        foreach ($periods as $period) {
            $affected += $this->refreshPeriod($period->grain, $period->period_start);
        }

        return $affected;
    }

    private function refreshPeriod(string $grain, string $periodStart): int
    {
        $latestByKey = [];

        DB::table('geo_sales_snapshots')
            ->where('grain', $grain)
            ->where('period_start', $periodStart)
            ->orderBy('id')
            ->chunkById(2000, function ($rows) use (&$latestByKey) {
                foreach ($rows as $row) {
                    $key = $this->dedupKey($row->grain, $row->asin, $row->ship_to_province_raw, $row->ship_to_city_raw, $row->ship_to_fsa_raw, $row->period_start);
                    if (! isset($latestByKey[$key]) || $row->pulled_at > $latestByKey[$key]->pulled_at) {
                        $latestByKey[$key] = $row;
                    }
                }
            });

        $rows = [];
        foreach ($latestByKey as $dedupKey => $row) {
            $rows[] = [
                'dedup_key' => $dedupKey, 'grain' => $row->grain, 'source_view' => $row->source_view, 'schema_version' => $row->schema_version,
                'query_hash' => $row->query_hash, 'asin' => $row->asin, 'ship_to_country_code' => $row->ship_to_country_code,
                'ship_to_province_raw' => $row->ship_to_province_raw, 'ship_to_province_code' => $row->ship_to_province_code,
                'ship_to_city_raw' => $row->ship_to_city_raw, 'ship_to_city_normalized' => $row->ship_to_city_normalized,
                'ship_to_fsa_raw' => $row->ship_to_fsa_raw, 'ship_to_fsa_valid' => $row->ship_to_fsa_valid,
                'period_start' => $row->period_start, 'period_end' => $row->period_end, 'units' => $row->units,
                'revenue_amount' => $row->revenue_amount, 'revenue_currency' => $row->revenue_currency, 'pulled_at' => $row->pulled_at,
            ];
        }

        $affected = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('geo_sales_current')->upsert($chunk, ['dedup_key'], [
                'grain', 'source_view', 'schema_version', 'query_hash', 'asin', 'ship_to_country_code',
                'ship_to_province_raw', 'ship_to_province_code', 'ship_to_city_raw', 'ship_to_city_normalized',
                'ship_to_fsa_raw', 'ship_to_fsa_valid', 'period_start', 'period_end', 'units', 'revenue_amount', 'revenue_currency', 'pulled_at',
            ]);
            $affected += count($chunk);
        }

        return $affected;
    }

    private function dedupKey(string $grain, string $asin, ?string $provinceRaw, ?string $cityRaw, ?string $fsaRaw, string $periodStart): string
    {
        return hash('sha256', implode('|', [$grain, $asin, $provinceRaw ?? '', $cityRaw ?? '', $fsaRaw ?? '', $periodStart]));
    }

    /**
     * Found issue 45: which currency the stored revenue is in for a grain and
     * period. Rows from before the fix are USD until the history is pulled
     * again in CAD (`geo:backfill --restart`). 'mixed' means both, and the
     * page shows no revenue rather than adding the two together.
     */
    public function revenueCurrency(string $grain, string $startDate, string $endDate, ?string $provinceCode = null): ?string
    {
        $currencies = DB::table('geo_sales_current')->where('grain', $grain)
            ->where('period_start', '>=', $startDate)->where('period_start', '<=', $endDate)
            ->when($provinceCode !== null, fn ($q) => $q->where('ship_to_province_code', $provinceCode))
            ->whereNotNull('revenue_currency')->distinct()->pluck('revenue_currency')->all();

        return match (count($currencies)) {
            0 => null,
            1 => $currencies[0],
            default => 'mixed',
        };
    }

    /**
     * Province-level performance for a period: units/revenue, index vs.
     * population share (the default sort — raw units just tracks
     * population), and per-capita units.
     */
    public function getProvincePerformance(string $startDate, string $endDate): array
    {
        $rows = DB::table('geo_sales_current')
            ->selectRaw('ship_to_province_code as province_code, SUM(units) as units, SUM(revenue_amount) as revenue')
            ->where('grain', 'country_province')
            ->where('period_start', '>=', $startDate)->where('period_start', '<=', $endDate)
            ->whereNotNull('ship_to_province_code')
            ->groupBy('ship_to_province_code')
            ->get();

        $totalUnits = $rows->sum('units');
        $pops = GeoProvinceLookup::query()->distinct()->pluck('population', 'province_code');
        $totalPop = $pops->sum();
        $currency = $this->revenueCurrency('country_province', $startDate, $endDate);

        $out = $rows->map(function ($r) use ($totalUnits, $pops, $totalPop, $currency) {
            $pop = $pops[$r->province_code] ?? null;
            $unitShare = $totalUnits > 0 ? $r->units / $totalUnits : null;
            $popShare = ($pop !== null && $totalPop > 0) ? $pop / $totalPop : null;
            $index = ($unitShare !== null && $popShare !== null && $popShare > 0) ? round($unitShare / $popShare * 100, 1) : null;

            return [
                'province_code' => $r->province_code,
                'units' => (int) $r->units,
                'revenue' => $currency === 'mixed' ? null : (float) $r->revenue,
                'revenue_currency' => $currency,
                'population' => $pop,
                'index_vs_population' => $index,
                'per_capita_units' => ($pop !== null && $pop > 0) ? round($r->units / $pop * 1000, 3) : null,
                'share_of_national_pct' => $unitShare !== null ? round($unitShare * 100, 1) : null,
            ];
        })->sortByDesc(fn ($r) => $r['index_vs_population'] ?? -1)->values()->all();

        return $out;
    }

    /**
     * Same trailing-window growth as getTrailingGrowth(), but for every
     * province at once in a single query instead of one call per province
     * — legacy measured looping the single-province version at 13
     * provinces x 2 queries contributing to an 11-18s page load.
     *
     * @return array<string, array{current_units: int, prior_units: int, growth_pct: ?float, below_volume_floor: bool, window_weeks: int}>
     */
    public function getAllProvincesTrailingGrowth(int $weeks, int $minUnits): array
    {
        $todayEnd = now()->toDateString();
        $currentStart = now()->subWeeks($weeks)->toDateString();
        $priorEnd = Carbon::parse($currentStart)->subDay()->toDateString();
        $priorStart = Carbon::parse($priorEnd)->subWeeks($weeks)->toDateString();

        $rows = DB::table('geo_sales_current')
            ->selectRaw('ship_to_province_code as province_code,
                SUM(CASE WHEN period_start >= ? AND period_start <= ? THEN units ELSE 0 END) as current_units,
                SUM(CASE WHEN period_start >= ? AND period_start <= ? THEN units ELSE 0 END) as prior_units', [
                $currentStart, $todayEnd, $priorStart, $priorEnd,
            ])
            ->where('grain', 'country_province')
            ->whereNotNull('ship_to_province_code')
            ->where('period_start', '>=', $priorStart)->where('period_start', '<=', $todayEnd)
            ->groupBy('ship_to_province_code')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $currentUnits = (int) $r->current_units;
            $priorUnits = (int) $r->prior_units;
            $belowFloor = $currentUnits < $minUnits && $priorUnits < $minUnits;
            $growthPct = (! $belowFloor && $priorUnits > 0) ? round(($currentUnits - $priorUnits) / $priorUnits * 100, 1) : null;
            $out[$r->province_code] = [
                'current_units' => $currentUnits, 'prior_units' => $priorUnits,
                'growth_pct' => $growthPct, 'below_volume_floor' => $belowFloor, 'window_weeks' => $weeks,
            ];
        }

        return $out;
    }

    /**
     * Province-level availability score from the EXISTING Price Monitor
     * data — no new scraping. Fraction of tracked ASINs with a genuine
     * priced offer (not 'nooffer'/'blocked') in that province on the
     * latest scan run.
     *
     * @return array<string, array{as_of: string, availability_pct: float, avg_delivery_days: ?float, total_tracked: int}>
     */
    public function getAllProvincesAvailability(): array
    {
        $latestRun = DB::table('scan_runs')->orderByDesc('run_date')->orderByDesc('id')->first();
        if (! $latestRun) {
            return [];
        }

        // Price Monitor's checks are `price_observations` here; `evaluation`
        // keeps the old status. B.3: a blocked, failed or unreadable page says
        // nothing about availability, so it is left out instead of counting
        // as "no offer" (the old app stored all three as no offer).
        $rows = DB::table('price_observations')
            ->selectRaw("province_code, COUNT(*) as total,
                SUM(evaluation IN ('ok', 'discounted', 'belowcost')) as available,
                AVG(delivery_days) as avg_delivery_days")
            ->where('scan_run_id', $latestRun->id)
            ->whereNotIn('status', ['blocked', 'fetch_failed', 'parse_failed'])
            ->groupBy('province_code')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            if ((int) $r->total === 0) {
                continue;
            }
            $out[$r->province_code] = [
                'as_of' => $latestRun->run_date,
                'availability_pct' => round((int) $r->available / (int) $r->total * 100, 1),
                'avg_delivery_days' => $r->avg_delivery_days !== null ? round((float) $r->avg_delivery_days, 1) : null,
                'total_tracked' => (int) $r->total,
            ];
        }

        return $out;
    }

    /**
     * The three-state classification: sales level/growth alone is
     * confounded by Amazon's own fulfillment placement. Thresholds
     * (70%/50% availability, index 100 as the strong/weak line) are
     * intentionally simple — a first pass, not a tuned model.
     */
    public function classifyRegion(?float $indexVsPopulation, ?array $availability): array
    {
        if ($availability === null) {
            return ['state' => 'unknown', 'label' => 'No availability data', 'action' => 'Availability overlay not available for this region/period.'];
        }
        $strongSales = $indexVsPopulation !== null && $indexVsPopulation >= 100;
        $goodAvailability = $availability['availability_pct'] >= 70;
        $poorAvailability = $availability['availability_pct'] < 50;

        if ($strongSales && $goodAvailability) {
            return ['state' => 'strong', 'label' => 'Genuine regional strength', 'action' => 'Marketing / distribution opportunity'];
        }
        if (! $strongSales && $poorAvailability) {
            return ['state' => 'supply_constrained', 'label' => 'Supply-constrained, not weak demand', 'action' => 'Fix with Amazon — regional FC allocation'];
        }
        if (! $strongSales && $goodAvailability) {
            return ['state' => 'weak', 'label' => 'Genuine regional weakness', 'action' => 'Marketing or product-fit question'];
        }

        return ['state' => 'mixed', 'label' => 'Mixed signal', 'action' => "Worth a closer look — doesn't fit a clean bucket"];
    }

    /**
     * Regional seasonal indices — a REGIONAL index per province, never one
     * national index applied everywhere. Index = that month's average
     * units for this province (across however many distinct years of
     * history are on file) relative to this province's own overall
     * monthly average. 100 = an average month for that specific province.
     */
    public function computeSeasonalityIndices(): int
    {
        // Grouped in PHP rather than via SQL YEAR()/MONTH() (MySQL-only)
        // so this runs identically on MySQL and SQLite — same reasoning
        // as refreshCurrentTable()'s PHP-computed dedup key.
        $sumsByProvinceYearMonth = [];
        DB::table('geo_sales_current')
            ->where('grain', 'country_province')
            ->whereNotNull('ship_to_province_code')
            ->orderBy('id')
            ->chunkById(2000, function ($rows) use (&$sumsByProvinceYearMonth) {
                foreach ($rows as $r) {
                    $date = Carbon::parse($r->period_start);
                    $key = $r->ship_to_province_code.'|'.$date->year.'|'.$date->month;
                    $sumsByProvinceYearMonth[$key] = ($sumsByProvinceYearMonth[$key] ?? 0) + (int) $r->units;
                }
            });

        $byProvinceMonth = [];
        foreach ($sumsByProvinceYearMonth as $key => $units) {
            [$province, , $month] = explode('|', $key);
            $byProvinceMonth[$province][(int) $month][] = $units;
        }

        $written = 0;
        foreach ($byProvinceMonth as $province => $months) {
            $monthAverages = [];
            foreach ($months as $mo => $unitsList) {
                $monthAverages[$mo] = array_sum($unitsList) / count($unitsList);
            }
            $overallAverage = array_sum($monthAverages) / count($monthAverages);
            if ($overallAverage <= 0) {
                continue;
            }

            foreach ($monthAverages as $mo => $avg) {
                $index = round($avg / $overallAverage * 100, 1);
                GeoSeasonalityIndex::updateOrCreate(
                    ['province_code' => $province, 'month_of_year' => $mo],
                    ['seasonal_index' => $index, 'based_on_months' => count($months[$mo]), 'computed_at' => now()]
                );
                $written++;
            }
        }

        return $written;
    }

    /** Current calendar month's seasonal index per province, for Marketplace Forecast's cross-check display. Low based_on_months confidence is still returned, not hidden — the caller should show it as low-confidence. */
    public function getCurrentMonthSeasonality(): array
    {
        return GeoSeasonalityIndex::where('month_of_year', now()->month)
            ->orderByDesc('seasonal_index')
            ->get(['province_code', 'seasonal_index', 'based_on_months'])
            ->all();
    }

    public function backfillState(string $grain): ?GeoBackfillState
    {
        return GeoBackfillState::find($grain);
    }
}
