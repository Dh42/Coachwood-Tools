<?php

namespace App\Legacy;

use App\Amazon\Ingestion\IngestionParams;
use App\Forecast\ForecastInputs;
use App\Services\PurchaseOrders\PoForecastBlocked;
use App\Services\PurchaseOrders\PoForecastService;
use App\Services\StockForecast\StockForecastBlocked;
use App\Services\StockForecast\StockForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `compare:forecast` (Phase 3, batch 4). Counts, hashes and percentages only.
 *
 * - Every copied table, hashed a chunk at a time.
 * - The recomputed runs: PO Forecasting and Stock Forecast run again here,
 *   from this app's data, for the date of the old app's latest run, and are
 *   checked per ASIN against that run. See poForecast() and stockForecast().
 */
final class ForecastComparison
{
    /** @return list<array{section: string, old_rows: int, new_rows: int, old_hash: string, new_hash: string, match: bool, note?: string}> */
    public function run(): array
    {
        $sections = [];
        $tables = ForecastImporter::TABLES + ['po_coverage_targets' => ForecastImporter::COVERAGE_TARGETS];
        foreach ($tables as $table => $columns) {
            [$oldRows, $oldHash] = RowHasher::hashTable('legacy', $table, $columns);
            [$newRows, $newHash] = RowHasher::hashTable(null, $table, $columns);
            $sections[] = ['section' => $table, 'old_rows' => $oldRows, 'new_rows' => $newRows, 'old_hash' => $oldHash, 'new_hash' => $newHash, 'match' => $oldHash === $newHash];
        }

        $sections[] = $this->poForecast();
        $sections[] = $this->stockForecast();

        return $sections;
    }

    /**
     * PO Forecasting's current simulator run here for the day of the old
     * app's latest run, per ASIN: weekly velocity and inventory (the inputs)
     * and the predicted units (the result). The old 13-day chunks counted
     * the days at chunk edges twice (found issue 49), and the old run pulled
     * live, so its last days may not have been reported yet: velocity and
     * inventory are checked under each reading. Rows this app adds for
     * active products the old run left out (B.1) are counted apart.
     *
     * @return array<string, mixed>
     */
    private function poForecast(): array
    {
        $section = ['section' => 'PO Forecasting (recomputed)', 'old_hash' => '-', 'new_hash' => '-'];
        // The latest old run that forecast anything: the old app saved runs whose
        // inventory pull had failed, with every ASIN "no inventory data" (B.1,
        // found issue 48). This app refuses such a run, so there is nothing to compare.
        $runs = DB::connection('legacy')->table('po_forecast_runs')->orderByDesc('run_at')->orderByDesc('id');
        $run = (clone $runs)->where('asin_count', '>', 0)->first();
        if ($run === null) {
            return $section + ['old_rows' => 0, 'new_rows' => 0, 'match' => true, 'note' => 'the old app has no run that forecast any ASIN'];
        }
        $skipped = (clone $runs)->where('run_at', '>', $run->run_at)->count();
        $day = CarbonImmutable::parse($run->run_at)->startOfDay();
        $old = DB::connection('legacy')->table('po_forecast_results')->where('run_id', $run->id)->get()->keyBy('asin');

        try {
            $computed = app(PoForecastService::class)->compute('current', $day);
        } catch (PoForecastBlocked $e) {
            return $section + ['old_rows' => $old->count(), 'new_rows' => 0, 'match' => false, 'note' => $e->getMessage()];
        }
        $new = collect($computed->rows);
        $window = (int) $computed->params->velocity_window_days;

        $tolerance = IngestionParams::current()->gateTolerancePct;
        $same = fn ($a, $b) => abs((float) $a - (float) $b) < 0.015 || AmazonDataComparison::diffPct($a, $b) <= $tolerance;
        $inputs = app(ForecastInputs::class);

        // The old run pulled sales live in 13-day chunks, [-90, -77], [-77, -64]
        // ... [-12, 0], each end day included, so the days at chunk edges were
        // counted twice (found issue 49). A chunk whose report failed or timed
        // out was dropped without a word, and the last days may not have been
        // reported yet. So the check finds the chunks received and the days
        // unreported that explain the most old velocities: one choice for the
        // whole run, since the old run made one set of requests.
        $chunks = [];
        for ($start = $window; $start > 0; $start -= 13) {
            $chunks[] = [$start, max(0, $start - 13)];
        }
        $chunkUnits = [];
        foreach (range(0, 3) as $lag) {
            foreach ($chunks as $k => [$from, $to]) {
                $last = max($to, 1 + $lag);
                $chunkUnits[$lag][$k] = $from >= $last ? $inputs->orderedUnits($day->subDays($from), $day->subDays($last)) : [];
            }
        }
        $oldChunks = function (int $lag, int $mask, string $asin) use ($chunks, $chunkUnits, $window): float {
            $units = 0;
            foreach (array_keys($chunks) as $k) {
                $units += ($mask & (1 << $k)) ? ($chunkUnits[$lag][$k][$asin] ?? 0) : 0;
            }

            return round($units / $window * 7, 2);
        };
        $inBoth = $new->keys()->intersect($old->keys());
        $all = (1 << count($chunks)) - 1;
        $best = null;
        foreach (range(0, 3) as $lag) {
            for ($mask = $all; $mask > 0; $mask--) {
                $hits = $inBoth->filter(fn ($asin) => $same($oldChunks($lag, $mask, $asin), $old[$asin]->baseline_weekly_velocity))->count();
                if ($best === null || $hits > $best['hits']) {
                    $best = ['lag' => $lag, 'mask' => $mask, 'hits' => $hits];
                }
            }
        }
        $lost = collect($chunks)->filter(fn ($c, $k) => ! ($best['mask'] & (1 << $k)))
            ->map(fn ($c) => $day->subDays($c[0])->toDateString().' to '.$day->subDays($c[1])->toDateString())->implode(' and ');
        $bestLabel = sprintf('old, best fit (%s, last %d day(s) unreported)', $lost === '' ? 'every chunk received' : "chunk {$lost} lost", $best['lag']);

        $velocity = [
            'this app (to yesterday, each day once)' => fn (string $asin) => round((float) $new[$asin]['baseline_weekly_velocity'], 2),
            'old, every chunk, edges twice' => fn (string $asin) => $oldChunks(0, $all, $asin),
            $bestLabel => fn (string $asin) => $oldChunks($best['lag'], $best['mask'], $asin),
        ];

        // Inventory: the freshest row of the week ending 3 days before. The old
        // app read a row Amazon sent with no on-hand figure as 0; here it is
        // unknown ("no inventory data").
        $withEmpty = [];
        foreach (DB::table('amazon_asin_daily_facts')->whereBetween('fact_date', [$day->subDays(10)->toDateString(), $day->subDays(3)->toDateString()])
            ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')->whereNotNull('inventory_observed_at')
            ->orderBy('fact_date')->get(['asin', 'sellable_on_hand_units']) as $r) {
            $withEmpty[$r->asin] = (int) ($r->sellable_on_hand_units ?? 0);
        }
        $inventory = [
            'this app' => fn (string $asin) => $new[$asin]['current_inventory_units'] === null ? null : (int) $new[$asin]['current_inventory_units'],
            'old, an empty figure as 0' => fn (string $asin) => $withEmpty[$asin] ?? null,
        ];

        $velocityMatched = array_fill_keys(array_keys($velocity), 0);
        $inventoryMatched = array_fill_keys(array_keys($inventory), 0);
        $counts = ['predicted units' => 0];
        $errors = [];
        $both = 0;
        foreach ($new as $asin => $n) {
            $o = $old[$asin] ?? null;
            if ($o === null) {
                continue;
            }
            $both++;
            foreach ($velocity as $label => $reading) {
                $velocityMatched[$label] += $same($reading($asin), $o->baseline_weekly_velocity) ? 1 : 0;
            }
            $oldUnits = $o->current_inventory_units === null ? null : (int) $o->current_inventory_units;
            foreach ($inventory as $label => $reading) {
                $inventoryMatched[$label] += $reading($asin) === $oldUnits ? 1 : 0;
            }
            $counts['predicted units'] += $same($n['total_units_mid'], $o->total_units_mid) ? 0 : 1;
            if (($n['fetch_error'] ?? null) !== $o->fetch_error) {
                $key = 'old '.($o->fetch_error ?? 'none').', here '.($n['fetch_error'] ?? 'none');
                $errors[$key] = ($errors[$key] ?? 0) + 1;
            }
        }
        $onlyOld = $old->keys()->diff($new->keys())->count();
        $added = $new->keys()->diff($old->keys());
        $addedNoSales = $added->filter(fn ($asin) => ($new[$asin]['fetch_error'] ?? null) === 'no sales velocity')->count();
        $onlyNew = $added->count() - $addedNoSales;

        $list = fn (array $counts) => collect($counts)->map(fn ($c, $l) => "{$l} {$c}")->implode(', ');
        $note = sprintf('run of %s, %d ASINs in both; weekly velocity matching the old app: %s; inventory matching the old app: %s; differing: %s',
            $day->toDateString(), $both, $list($velocityMatched), $list($inventoryMatched), $list($counts));
        if ($errors !== []) {
            $note .= '; errors differing: '.$list($errors);
        }
        if ($skipped > 0) {
            $note .= "; {$skipped} later old run(s) forecast no ASIN (their inventory pull had failed) and were skipped";
        }
        if ($addedNoSales > 0) {
            $note .= "; rows added for active products with no sales (B.1): {$addedNoSales}";
        }
        if ($onlyOld + $onlyNew > 0) {
            $note .= "; only in the old app: {$onlyOld}, only here: {$onlyNew}";
        }

        // The inputs match when one reading explains every ASIN's velocity and
        // one explains its inventory. Predicted units also depend on today's
        // PO classification and targets, so they're shown, not gated.
        $inputsMatch = $both > 0 && max($velocityMatched) === $both && max($inventoryMatched) === $both && $onlyOld + $onlyNew === 0;

        return $section + ['old_rows' => $old->count(), 'new_rows' => $new->count(), 'match' => $inputsMatch, 'note' => $note];
    }

    /**
     * Stock Forecast run here for the old app's latest `run_date`, per active
     * product. Each product's average is checked against this app's window
     * and the two possible old readings, and the note says which one the old
     * figures match (the server run of 2026-11-30: chunk edges counted twice,
     * found issue 49). The run is repeated with the old averages, so the risk
     * and stock-out differences left come from the open POs.
     *
     * @return array<string, mixed>
     */
    private function stockForecast(): array
    {
        $section = ['section' => 'Stock Forecast (recomputed)', 'old_hash' => '-', 'new_hash' => '-'];
        // The latest old run with any inventory: the old app saved runs whose
        // inventory pull had failed, every product "no inventory data" (found issue 48).
        $date = DB::connection('legacy')->table('stock_forecast')->where('risk_status', '!=', 'no_inventory_data')->max('run_date');
        if ($date === null) {
            return $section + ['old_rows' => 0, 'new_rows' => 0, 'match' => true, 'note' => 'the old app has no run with inventory to compare'];
        }
        $skipped = DB::connection('legacy')->table('stock_forecast')->where('run_date', '>', $date)->distinct()->count('run_date');
        $day = CarbonImmutable::parse($date)->startOfDay();
        $old = DB::connection('legacy')->table('stock_forecast')->whereDate('run_date', $day->toDateString())->get()->keyBy('asin');

        try {
            $service = app(StockForecastService::class);
            $gathered = $service->gatherInputs($day);
            $new = collect($service->forecastRows($day, $gathered))->keyBy('asin');
        } catch (StockForecastBlocked $e) {
            return $section + ['old_rows' => $old->count(), 'new_rows' => 0, 'match' => false, 'note' => $e->getMessage()];
        }

        // Average daily sales under each reading of the window, per ASIN.
        $inputs = app(ForecastInputs::class);
        $units = fn (int $from, int $to) => $inputs->orderedUnits($day->subDays($from), $day->subDays($to));
        $excluded = $units(33, 4);
        $doubled = $units(33, 3);
        foreach ([$units(20, 20), $units(7, 7)] as $edge) {
            foreach ($edge as $asin => $u) {
                $doubled[$asin] = ($doubled[$asin] ?? 0) + $u;
            }
        }
        $readings = ['this app (30 days to 3 days ago)' => null, 'old, end day left out' => $excluded, 'old, chunk edges counted twice' => $doubled];
        // The run again with the old averages, so risk and stock-out date
        // differences that remain come from the open POs (today's, not the old run's).
        $withOldAverages = collect($service->forecastRows($day, ['orderedUnits' => $doubled] + $gathered))->keyBy('asin');

        $tolerance = IngestionParams::current()->gateTolerancePct;
        $same = fn ($a, $b) => abs((float) $a - (float) $b) < 0.0015 || AmazonDataComparison::diffPct($a, $b) <= $tolerance;
        $matchedBy = array_fill_keys(array_keys($readings), 0);
        $counts = ['inventory' => 0, 'risk' => 0, 'stock-out date' => 0, 'next PO' => 0];
        $withOld = ['risk' => 0, 'stock-out date' => 0];
        $both = 0;
        foreach ($new as $asin => $n) {
            $o = $old[$asin] ?? null;
            if ($o === null) {
                continue;
            }
            $both++;
            foreach ($readings as $label => $byAsin) {
                $avg = $byAsin === null ? $n['avg_daily_sales'] : round(($byAsin[$asin] ?? 0) / 30, 3);
                $matchedBy[$label] += $same($avg, $o->avg_daily_sales) ? 1 : 0;
            }
            $counts['inventory'] += (int) $n['current_inventory_units'] !== (int) $o->current_inventory_units ? 1 : 0;
            $counts['risk'] += $n['risk_status'] !== $o->risk_status ? 1 : 0;
            $counts['stock-out date'] += self::day($n['projected_stockout_date']) !== self::day($o->projected_stockout_date) ? 1 : 0;
            $counts['next PO'] += self::day($n['next_po_arrival_date']) !== self::day($o->next_po_arrival_date) ? 1 : 0;
            $w = $withOldAverages[$asin];
            $withOld['risk'] += $w['risk_status'] !== $o->risk_status ? 1 : 0;
            $withOld['stock-out date'] += self::day($w['projected_stockout_date']) !== self::day($o->projected_stockout_date) ? 1 : 0;
        }
        $onlyOld = $old->keys()->diff($new->keys())->count();
        $onlyNew = $new->keys()->diff($old->keys())->count();

        $note = sprintf('run of %s, %d products in both; average daily sales matching the old app: %s; differing: %s',
            $day->toDateString(), $both,
            collect($matchedBy)->map(fn ($c, $l) => "{$l} {$c}")->implode(', '),
            collect($counts)->map(fn ($c, $l) => "{$l} {$c}")->implode(', '));
        $note .= '; with the old averages: '.collect($withOld)->map(fn ($c, $l) => "{$l} {$c}")->implode(', ');
        if ($onlyOld + $onlyNew > 0) {
            $note .= "; only in the old app: {$onlyOld}, only here: {$onlyNew}";
        }
        if ($skipped > 0) {
            $note .= "; {$skipped} later old run(s) had no inventory for any product (their pull had failed) and were skipped";
        }
        if (! $day->isSameDay(now())) {
            $note .= '; the old run is not from today, so open POs (today\'s) may differ';
        }

        // Inputs match when inventory agrees and every average matches under
        // one reading. Open POs are today's, so for an older run the next PO
        // can't be checked and is shown only.
        $inputsMatch = $both > 0 && $counts['inventory'] === 0 && max($matchedBy) === $both && $onlyOld + $onlyNew === 0;
        $posChecked = $day->isSameDay(now());

        return $section + ['old_rows' => $old->count(), 'new_rows' => $new->count(), 'match' => $inputsMatch && (! $posChecked || $counts['next PO'] === 0), 'note' => $note];
    }

    private static function day(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }
}
