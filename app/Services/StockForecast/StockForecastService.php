<?php

namespace App\Services\StockForecast;

use App\Forecast\ForecastInputs;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The old Stock Forecast (stock_forecast.php, then the old app's
 * StockForecastService), moved as is (decision 2026-11-29, Phase 3 batch 4):
 * computeForecast() is unchanged. What changed is where the inputs come
 * from. The old service pulled three things from SP-API on every run; they
 * are now read from this app's data through ForecastInputs, and nothing here
 * calls Amazon:
 *
 * - Ordered units: Phase 1's daily sales facts (the same Reports API
 *   report). See salesWindow() for the days.
 * - Inventory: the daily facts' sellable on-hand units, the freshest day in
 *   [today − 10, today − 3], as the old 7-day trailing inventory report.
 * - Open POs: `amazon_open_po_lines`, the latest `amazon:ingest
 *   open-purchase-orders` pull (New and Acknowledged, created in the last
 *   180 days), arriving ship-window end + PO_LEAD_TIME_DAYS.
 *
 * B.1, missing data blocks the run: the old tool treated a failed pull as
 * zero (a failed PO page was skipped, a report that never finished gave no
 * rows), so a bad day's run quietly marked products "no inventory data" or
 * dropped their incoming POs. gatherInputs() refuses instead.
 *
 * Compute is split from persist: forecastRows() returns a day's rows without
 * writing, for `stock-forecast:run` to save and `compare:forecast` to check
 * against the old app's rows.
 */
class StockForecastService
{
    /** Amazon's Vendor Retail Analytics reports run ~72 hours behind. */
    public const REPORTING_LAG_DAYS = 3;

    /** Ordered units are averaged over this many days. */
    public const SALES_WINDOW_DAYS = 30;

    /** Inventory is the freshest day in the REPORTING_LAG_DAYS-ending window this many days longer. */
    public const INVENTORY_LOOKBACK_DAYS = 7;

    /** Pickup-to-delivery lead time added to a PO's ship-window end date to estimate arrival. */
    public const PO_LEAD_TIME_DAYS = 35;

    /** The open-PO pull runs daily; older than this and the run refuses (B.1). */
    public const OPEN_ORDERS_MAX_AGE_HOURS = 30;

    public function __construct(private readonly ForecastInputs $inputs) {}

    /**
     * The days whose ordered units are averaged, both ends inclusive.
     *
     * The old service asked GET_VENDOR_SALES_REPORT for dataStartTime
     * today − 33 to dataEndTime today − 3 (both at 00:00Z), in up to 13-day
     * chunks where each chunk started on the day the one before ended:
     * [−33, −20], [−20, −7], [−7, −3]. Amazon includes the day dataEndTime
     * falls on (the old app confirmed this live for WEEK requests ending on a
     * Saturday at 00:00Z), so those chunks covered the 31 days −33 to −3,
     * with −20 and −7 counted twice, 33 days of sales divided by 30. Read
     * from code, not run.
     *
     * This keeps the old window's last day and its divisor, and takes 30
     * days each once: today − 32 to today − 3. For steady sales the old
     * average was about 10% higher (33 days over 30).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function salesWindow(CarbonInterface $today): array
    {
        $to = Carbon::parse($today->toDateString())->subDays(self::REPORTING_LAG_DAYS);

        return [$to->copy()->subDays(self::SALES_WINDOW_DAYS - 1), $to];
    }

    /**
     * The days whose freshest sellable on-hand units are taken: the old
     * 7-day trailing report, dataStartTime today − 10 to dataEndTime today − 3.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function inventoryWindow(CarbonInterface $today): array
    {
        $to = Carbon::parse($today->toDateString())->subDays(self::REPORTING_LAG_DAYS);

        return [$to->copy()->subDays(self::INVENTORY_LOOKBACK_DAYS), $to];
    }

    /**
     * Ordered units per ASIN over salesWindow().
     *
     * @return array<string, int>
     */
    public function fetchRecentOrderedUnits(CarbonInterface $today): array
    {
        [$from, $to] = $this->salesWindow($today);

        return $this->inputs->orderedUnits($from->toImmutable(), $to->toImmutable());
    }

    /**
     * The freshest sellable on-hand units per ASIN in inventoryWindow().
     *
     * @return array<string, array{units: int, asOf: ?string}>
     */
    public function fetchCurrentInventory(CarbonInterface $today): array
    {
        [$from, $to] = $this->inventoryWindow($today);

        return $this->inputs->inventory($from->toImmutable(), $to->toImmutable());
    }

    /**
     * Every open purchase order line, bucketed into per-ASIN incoming events
     * by estimated arrival date (ship-window end + PO_LEAD_TIME_DAYS).
     *
     * @return array<string, array<int, array{date: string, units: int}>>
     */
    public function fetchOpenPurchaseOrders(): array
    {
        return $this->inputs->openOrderArrivals(self::PO_LEAD_TIME_DAYS);
    }

    /**
     * The three inputs for a run on $today, or StockForecastBlocked when
     * any of them is unusable (B.1). The message gives dates and counts only.
     *
     * @return array{orderedUnits: array<string, int>, inventory: array<string, array{units: int, asOf: ?string}>, incoming: array<string, array<int, array{date: string, units: int}>>}
     *
     * @throws StockForecastBlocked
     */
    public function gatherInputs(CarbonInterface $today): array
    {
        $problems = [];

        [$salesFrom, $salesTo] = $this->salesWindow($today);
        $missingDays = $this->inputs->missingSalesDays($salesFrom->toImmutable(), $salesTo->toImmutable());
        if ($missingDays !== []) {
            $problems[] = sprintf('%d of %d sales day(s) from %s to %s are missing, quarantined or not pulled yet',
                count($missingDays), self::SALES_WINDOW_DAYS, $salesFrom->toDateString(), $salesTo->toDateString());
        }

        $pulledAt = $this->inputs->openOrdersPulledAt();
        if ($pulledAt === null) {
            $problems[] = 'Amazon\'s open purchase orders have not been pulled (amazon:ingest open-purchase-orders)';
        } elseif (($pulled = Carbon::parse($pulledAt))->lt(now()->subHours(self::OPEN_ORDERS_MAX_AGE_HOURS))) {
            $problems[] = sprintf('the latest open purchase order pull is %d hour(s) old (the limit is %d)',
                (int) floor($pulled->diffInHours(now(), true)), self::OPEN_ORDERS_MAX_AGE_HOURS);
        }

        $inventory = $this->fetchCurrentInventory($today);
        if ($inventory === []) {
            [$invFrom, $invTo] = $this->inventoryWindow($today);
            $problems[] = sprintf('no ASIN has Amazon inventory from %s to %s', $invFrom->toDateString(), $invTo->toDateString());
        }

        if ($problems !== []) {
            throw new StockForecastBlocked('Stock forecast not run, nothing written: '.implode('; ', $problems).'.');
        }

        return [
            'orderedUnits' => $this->fetchRecentOrderedUnits($today),
            'inventory' => $inventory,
            'incoming' => $this->fetchOpenPurchaseOrders(),
        ];
    }

    /**
     * One row per active product for a run on $today, keyed by
     * `stock_forecast` column, without writing anything. The old command's
     * per-product loop, unchanged.
     *
     * @param  array{orderedUnits: array<string, int>, inventory: array<string, array{units: int, asOf: ?string}>, incoming: array<string, array<int, array{date: string, units: int}>>}|null  $inputs  from gatherInputs(); gathered here when null
     * @return list<array<string, mixed>>
     *
     * @throws StockForecastBlocked
     */
    public function forecastRows(CarbonInterface $today, ?array $inputs = null): array
    {
        $today = Carbon::parse($today->toDateString());
        $inputs ??= $this->gatherInputs($today);
        ['orderedUnits' => $orderedUnitsByAsin, 'inventory' => $inventoryByAsin, 'incoming' => $incomingByAsin] = $inputs;

        $rows = [];
        foreach (Product::active()->orderBy('id')->get() as $product) {
            $asin = $product->asin;
            $avgDailySales = round(($orderedUnitsByAsin[$asin] ?? 0) / self::SALES_WINDOW_DAYS, 3);
            $base = ['product_id' => $product->id, 'run_date' => $today->toDateString(), 'asin' => $asin, 'sku' => $product->sku, 'avg_daily_sales' => $avgDailySales];

            if (! isset($inventoryByAsin[$asin])) {
                $rows[] = $base + [
                    'current_inventory_units' => 0, 'inventory_as_of_date' => null, 'simple_days_of_stock' => null,
                    'projected_stockout_date' => null, 'next_po_arrival_date' => null, 'next_po_incoming_units' => null,
                    'risk_status' => 'no_inventory_data', 'fetch_error' => 'No inventory report row for this ASIN this run',
                ];

                continue;
            }

            $inventory = $inventoryByAsin[$asin];
            $forecast = $this->computeForecast((float) $inventory['units'], $avgDailySales, $incomingByAsin[$asin] ?? [], $today);

            $rows[] = $base + [
                'current_inventory_units' => $inventory['units'], 'inventory_as_of_date' => $inventory['asOf'],
                'simple_days_of_stock' => $forecast['simpleDays'], 'projected_stockout_date' => $forecast['stockoutDate'],
                'next_po_arrival_date' => $forecast['nextPoDate'], 'next_po_incoming_units' => $forecast['nextPoUnits'],
                'risk_status' => $forecast['risk'], 'fetch_error' => null,
            ];
        }

        return $rows;
    }

    /**
     * "Will this run out before enough of what's already on order actually
     * arrives?" — a full day-by-day simulation, not just "does the nearest PO
     * arrive before the naive stockout date." Walks forward from today, day
     * by day, depleting at the average daily rate and crediting every known
     * future PO on its arrival date, finding the first day the running
     * balance would go negative — using the full incoming schedule together,
     * not just its earliest entry.
     *
     * Incoming events with an arrival date already in the past are filtered
     * out before the simulation runs — confirmed live against real data,
     * roughly a quarter of "open" (not yet Closed) POs have a formula-
     * estimated arrival date that's already passed without the PO being
     * marked received; counting those as incoming was the single biggest
     * source of wrong "ok" verdicts before this fix.
     *
     * simpleDays is left as the plain snapshot metric (current inventory ÷
     * daily sales, ignoring restocks) on purpose — it answers a different,
     * simpler question than the risk simulation. Horizon cutoff (90 days)
     * unchanged from legacy: a product with negligible sales velocity and
     * nothing incoming would otherwise technically qualify as "at risk" with
     * a stockout projected years out — correct, but meaningless next to
     * items actually running low soon.
     *
     * @param  array<int, array{date: string, units: int}>  $incomingEvents
     * @return array{simpleDays: ?float, stockoutDate: ?string, nextPoDate: ?string, nextPoUnits: ?int, risk: string}
     */
    public function computeForecast(float $currentInventory, float $avgDailySales, array $incomingEvents, Carbon $today, int $horizonDays = 90): array
    {
        if ($avgDailySales <= 0) {
            return ['simpleDays' => null, 'stockoutDate' => null, 'nextPoDate' => null, 'nextPoUnits' => null, 'risk' => 'no_sales_data'];
        }

        $todayStr = $today->toDateString();
        $futureEvents = array_values(array_filter($incomingEvents, fn ($e) => $e['date'] >= $todayStr));

        $simpleDays = $currentInventory / $avgDailySales;

        $byDate = [];
        foreach ($futureEvents as $event) {
            $byDate[$event['date']] = ($byDate[$event['date']] ?? 0) + $event['units'];
        }
        ksort($byDate);
        $nextDate = array_key_first($byDate);
        $nextUnits = $nextDate !== null ? $byDate[$nextDate] : null;

        $trueStockoutDate = null;
        $balance = $currentInventory;
        for ($offset = 0; $offset <= $horizonDays; $offset++) {
            $date = $today->copy()->addDays($offset)->toDateString();
            if ($offset > 0) {
                $balance -= $avgDailySales;
            }
            if (isset($byDate[$date])) {
                $balance += $byDate[$date];
            }
            if ($balance < 0) {
                $trueStockoutDate = $date;
                break;
            }
        }

        return [
            'simpleDays' => round($simpleDays, 1),
            'stockoutDate' => $trueStockoutDate,
            'nextPoDate' => $nextDate,
            'nextPoUnits' => $nextUnits,
            'risk' => $trueStockoutDate !== null ? 'at_risk' : 'ok',
        ];
    }
}
