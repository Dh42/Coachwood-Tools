<?php

namespace App\Forecast\Engine;

use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Services\StockForecast\StockForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stock risk (spec 9.4): the old Stock Forecast's walk-forward, run on the
 * forecast engine instead of a flat 30-day average. Since the decision of
 * 2026-12-10 it is Stock Forecast's verdict: `stock-forecast:run` saves
 * verdictRows() each day, and the 30-day average's verdict is kept beside it.
 *
 * For each active ASIN it starts from Amazon's sellable on-hand units on
 * the day they were reported, takes away the live demand model's forecast
 * a day at a time (a week's mean over 7), adds confirmed open POs on their
 * estimated arrival (ship-window end + po_arrival_days), and reports the
 * first day the balance goes negative, up to stock_horizon_days ahead.
 *
 * - Confirmed means Amazon's PO is Acknowledged. New POs aren't credited;
 *   their units are shown on their own.
 * - Kept from the old tool [C]: a PO whose estimated arrival is already in
 *   the past is dropped, and counted.
 * - Days between the inventory date and the first forecast week use the
 *   first week's rate.
 *
 * build() stores nothing: it reads the latest live forecast run, the
 * inventory and the open POs each time, for the Lab's tab and for
 * verdictRows().
 */
final class StockRisk
{
    public const CONFIRMED_STATES = ['Acknowledged'];

    /** Weeks averaged for the "forecast per day" column. */
    private const RATE_WEEKS = 4;

    /** The weekly forecast run must be this recent for Stock Forecast to use it; older, and every product keeps the 30-day average. */
    public const MAX_RUN_AGE_DAYS = 14;

    public function __construct(private readonly StockForecastService $stockForecast) {}

    /**
     * @return array{run: ?ForecastRun, params: ForecastParams, today: string, rows: list<object>, stale_pos: int, open_pos_pulled_at: ?string, old_run_date: ?string}
     */
    public function build(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $p = ForecastParams::current();
        $run = ForecastRun::query()->where('model_key', $p->live_model_key)->where('status', 'ok')
            ->orderByDesc('origin_date')->orderByDesc('id')->first();
        $oldRunDate = DB::table('stock_forecast')->max('run_date');
        $base = ['run' => $run, 'params' => $p, 'today' => $today->toDateString(), 'rows' => [], 'stale_pos' => 0,
            'open_pos_pulled_at' => DB::table('amazon_open_po_lines')->max('pulled_at'), 'old_run_date' => $oldRunDate ? substr((string) $oldRunDate, 0, 10) : null];

        $weeks = [];
        $statuses = collect();
        if ($run !== null) {
            foreach (DB::table('forecast_result_weeks')->where('run_id', $run->id)->orderBy('week_start')->get(['asin', 'week_start', 'mean_units']) as $w) {
                $weeks[$w->asin][substr((string) $w->week_start, 0, 10)] = (float) $w->mean_units;
            }
            $statuses = DB::table('forecast_result_asins')->where('run_id', $run->id)->pluck('status', 'asin');
        }
        $inventory = $this->stockForecast->fetchCurrentInventory($today);
        $old = $oldRunDate === null ? collect() : DB::table('stock_forecast')->where('run_date', $oldRunDate)->get()->keyBy('asin');

        $todayStr = $today->toDateString();
        $horizonEnd = $today->addDays($p->stock_horizon_days)->toDateString();
        $confirmed = [];
        $unconfirmed = [];
        $stale = 0;
        foreach (DB::table('amazon_open_po_lines')->whereNotNull('window_end')->where('requested_quantity', '>', 0)->orderBy('id')
            ->get(['asin', 'status', 'window_end', 'requested_quantity']) as $line) {
            $arrival = CarbonImmutable::parse($line->window_end)->addDays($p->po_arrival_days)->toDateString();
            if ($arrival < $todayStr) {
                $stale++;

                continue;
            }
            if ($arrival > $horizonEnd) {
                continue;
            }
            if (in_array($line->status, self::CONFIRMED_STATES, true)) {
                $confirmed[$line->asin][$arrival] = ($confirmed[$line->asin][$arrival] ?? 0) + (int) $line->requested_quantity;
            } else {
                $unconfirmed[$line->asin] = ($unconfirmed[$line->asin] ?? 0) + (int) $line->requested_quantity;
            }
        }

        $rows = [];
        foreach (Product::active()->orderBy('asin')->get(['asin', 'sku', 'title']) as $product) {
            $asin = $product->asin;
            $arrivals = $confirmed[$asin] ?? [];
            ksort($arrivals);
            $row = (object) [
                'asin' => $asin, 'sku' => $product->sku, 'title' => $product->title,
                'on_hand' => $inventory[$asin]['units'] ?? null, 'as_of' => $inventory[$asin]['asOf'] ?? null,
                'daily_rate' => null, 'stockout_date' => null, 'walked_to' => null,
                'next_arrival' => array_key_first($arrivals), 'next_arrival_units' => $arrivals === [] ? null : reset($arrivals),
                'confirmed_units' => array_sum($arrivals), 'unconfirmed_units' => $unconfirmed[$asin] ?? 0,
                'forecast_status' => $statuses[$asin] ?? null,
                // The 30-day average's verdict: a row saved on the forecast keeps it in the avg30 columns.
                'old_risk' => ($o = $old->get($asin)) === null ? null : (($o->basis ?? 'average30') === 'forecast' ? $o->avg30_risk_status : $o->risk_status),
                'old_stockout_date' => $o === null ? null : (($o->basis ?? 'average30') === 'forecast' ? $o->avg30_stockout_date : $o->projected_stockout_date),
                'old_daily_rate' => $o !== null ? (float) $o->avg_daily_sales : null,
            ];

            if ($row->on_hand === null) {
                $row->risk = 'no_inventory_data';
            } elseif (! isset($weeks[$asin])) {
                $row->risk = 'no_forecast';
            } else {
                $this->walk($row, $weeks[$asin], $arrivals, $today, $horizonEnd);
            }
            $row->differs = $row->old_risk !== null && in_array($row->risk, ['ok', 'at_risk'], true)
                && in_array($row->old_risk, ['ok', 'at_risk'], true) && $row->risk !== $row->old_risk;
            $rows[] = $row;
        }

        return ['rows' => $rows, 'stale_pos' => $stale] + $base;
    }

    /**
     * Stock Forecast's rows for a run on $today (decision 2026-12-10): the
     * 30-day average's rows from StockForecastService::forecastRows(), each
     * with the forecast walk's verdict written over it where there is one.
     *
     * - A walk that ran (ok, at risk, or no demand forecast) decides the row:
     *   risk, stock-out date, days of stock at the forecast's daily rate, and
     *   the next confirmed PO. "No demand" is saved as no_sales_data, the
     *   status the page already has for a product with nothing selling.
     * - A product the model has no forecast for keeps the 30-day average,
     *   and so does every product when the live model's latest run is older
     *   than MAX_RUN_AGE_DAYS (the weekly run has failed twice).
     * - Either way the 30-day average's own verdict is kept in avg30_*.
     *
     * @param  list<array<string, mixed>>  $avg30Rows
     * @return array{rows: list<array<string, mixed>>, run: ?ForecastRun, usable: bool, on_forecast: int, on_average: int, oldest_usable: string}
     */
    public function verdictRows(array $avg30Rows, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $risk = $this->build($today);
        $oldestUsable = $today->subDays(self::MAX_RUN_AGE_DAYS)->toDateString();
        $usable = $risk['run'] !== null && substr((string) $risk['run']->origin_date, 0, 10) >= $oldestUsable;
        $byAsin = collect($risk['rows'])->keyBy('asin');

        $rows = [];
        $onForecast = 0;
        foreach ($avg30Rows as $row) {
            $walk = $byAsin->get($row['asin']);
            $row += [
                'basis' => 'average30', 'forecast_run_id' => null, 'forecast_daily_units' => null,
                'unconfirmed_po_units' => $walk?->unconfirmed_units,
                'avg30_risk_status' => $row['risk_status'], 'avg30_stockout_date' => $row['projected_stockout_date'],
            ];
            if ($usable && $walk !== null && $walk->daily_rate !== null && in_array($walk->risk, ['ok', 'at_risk', 'no_demand'], true)) {
                $onForecast++;
                $row = [
                    'basis' => 'forecast', 'forecast_run_id' => $risk['run']->id, 'forecast_daily_units' => $walk->daily_rate,
                    'simple_days_of_stock' => $walk->daily_rate > 0 ? round($walk->on_hand / $walk->daily_rate, 1) : null,
                    'projected_stockout_date' => $walk->stockout_date,
                    'next_po_arrival_date' => $walk->next_arrival, 'next_po_incoming_units' => $walk->next_arrival_units,
                    'risk_status' => $walk->risk === 'no_demand' ? 'no_sales_data' : $walk->risk,
                ] + $row;
            }
            $rows[] = $row;
        }

        return ['rows' => $rows, 'run' => $risk['run'], 'usable' => $usable, 'on_forecast' => $onForecast, 'on_average' => count($rows) - $onForecast, 'oldest_usable' => $oldestUsable];
    }

    /**
     * @param  array<string, float>  $weeks  week start (Sunday) => mean units
     * @param  array<string, int>  $arrivals  date => confirmed units
     */
    private function walk(object $row, array $weeks, array $arrivals, CarbonImmutable $today, string $horizonEnd): void
    {
        $firstWeek = array_key_first($weeks);
        $rate = function (CarbonImmutable $day) use ($weeks, $firstWeek): ?float {
            $sunday = $day->isSunday() ? $day : $day->previous(CarbonImmutable::SUNDAY);
            $key = $sunday->toDateString();

            return isset($weeks[$key]) ? $weeks[$key] / 7 : ($key < $firstWeek ? $weeks[$firstWeek] / 7 : null);
        };

        $todaySunday = $today->isSunday() ? $today : $today->previous(CarbonImmutable::SUNDAY);
        $upcoming = array_slice(array_values(array_filter($weeks, fn ($k) => $k >= $todaySunday->toDateString(), ARRAY_FILTER_USE_KEY)), 0, self::RATE_WEEKS);
        $row->daily_rate = $upcoming === [] ? null : round(array_sum($upcoming) / count($upcoming) / 7, 2);

        $balance = (float) $row->on_hand;
        $demand = 0.0;
        $day = CarbonImmutable::parse($row->as_of);
        $row->walked_to = $day->toDateString();
        while (($day = $day->addDay())->toDateString() <= $horizonEnd) {
            $r = $rate($day);
            if ($r === null) {
                break;
            }
            $balance -= $r;
            $demand += $r;
            $balance += $arrivals[$day->toDateString()] ?? 0;
            $row->walked_to = $day->toDateString();
            if ($balance < 0) {
                $row->stockout_date = $day->toDateString();
                break;
            }
        }

        $row->risk = $row->stockout_date !== null ? 'at_risk' : ($demand <= 0 ? 'no_demand' : 'ok');
    }
}
