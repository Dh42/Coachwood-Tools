<?php

namespace App\Forecast\Engine;

use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Services\StockForecast\StockForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stock risk (spec 9.4), in shadow: the old Stock Forecast's walk-forward,
 * run on the forecast engine instead of a flat 30-day average.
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
 * Nothing is stored: it reads the latest live forecast run, the inventory
 * and the open POs each time. It replaces nothing; the old Stock Forecast's
 * verdict is shown beside it.
 */
final class StockRisk
{
    public const CONFIRMED_STATES = ['Acknowledged'];

    /** Weeks averaged for the "forecast per day" column. */
    private const RATE_WEEKS = 4;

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
        if ($run === null) {
            return $base;
        }

        $weeks = [];
        foreach (DB::table('forecast_result_weeks')->where('run_id', $run->id)->orderBy('week_start')->get(['asin', 'week_start', 'mean_units']) as $w) {
            $weeks[$w->asin][substr((string) $w->week_start, 0, 10)] = (float) $w->mean_units;
        }
        $statuses = DB::table('forecast_result_asins')->where('run_id', $run->id)->pluck('status', 'asin');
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
                'next_arrival' => array_key_first($arrivals), 'confirmed_units' => array_sum($arrivals), 'unconfirmed_units' => $unconfirmed[$asin] ?? 0,
                'forecast_status' => $statuses[$asin] ?? null,
                'old_risk' => $old->get($asin)?->risk_status, 'old_stockout_date' => $old->get($asin)?->projected_stockout_date,
                'old_daily_rate' => $old->has($asin) ? (float) $old->get($asin)->avg_daily_sales : null,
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
