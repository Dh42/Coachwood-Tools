<?php

namespace App\Incidents\Rules;

use App\Incidents\Context;
use App\Incidents\Signal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Projected Amazon stock-out (spec 11.1): Stock Forecast's latest run puts
 * the stock-out within stock_out_days, and no PO arrives before it. The lost
 * units are daily sales × the days out of stock: until the next PO arrives,
 * or stock_out_days when none is due. Money: those units × contribution
 * (weighted) and × cost (gross).
 *
 * Version 2 (decision 2026-12-10): Stock Forecast's verdict now comes from
 * the forecast engine, so "daily sales" is the forecast's daily rate where
 * the row has one, and the next PO is the next confirmed one.
 */
final class StockOutRule implements Rule
{
    public function key(): string
    {
        return 'stock_out';
    }

    public function label(): string
    {
        return 'Projected Amazon stock-out';
    }

    public function version(): string
    {
        return 'stock_out@2';
    }

    public function needsCompleteSales(): bool
    {
        return true;
    }

    public function evaluate(Context $context): array
    {
        $p = $context->params;
        $runDate = DB::table('stock_forecast')->max('run_date');
        if ($runDate === null) {
            return [];
        }
        $limit = $context->today->addDays($p->stock_out_days)->toDateString();
        $rows = DB::table('stock_forecast')->where('run_date', $runDate)->whereNotNull('projected_stockout_date')
            ->where('projected_stockout_date', '<=', $limit)->orderBy('asin')->get();
        $signals = [];
        foreach ($rows as $r) {
            $stockOut = CarbonImmutable::parse($r->projected_stockout_date);
            $arrival = $r->next_po_arrival_date ? CarbonImmutable::parse($r->next_po_arrival_date) : null;
            if ($context->product($r->asin) === null || ($arrival !== null && $arrival->lte($stockOut))) {
                continue;
            }
            $daysOut = $arrival !== null ? (int) $stockOut->diffInDays($arrival) : $p->stock_out_days;
            $daily = (float) ($r->forecast_daily_units ?? $r->avg_daily_sales);
            $units = round($daily * $daysOut, 1);
            $daysUntil = max(0, (int) $context->today->diffInDays($stockOut, false));
            $signals[] = new Signal(
                type: $this->key(), key: 'stock_out:'.$r->asin, asin: $r->asin,
                summary: sprintf('Amazon runs out on %s (%d day(s)), %s.', $stockOut->format('M j'), $daysUntil,
                    $arrival ? 'and the next PO arrives '.$arrival->format('M j') : 'with no PO due'),
                evidence: [
                    'stock_forecast_run' => substr((string) $runDate, 0, 10), 'on_hand' => (int) $r->current_inventory_units, 'inventory_as_of' => $r->inventory_as_of_date,
                    'daily_units' => $daily, 'basis' => $r->basis, 'avg_daily_sales' => (float) $r->avg_daily_sales, 'stock_out_date' => $stockOut->toDateString(), 'next_po_arrival' => $arrival?->toDateString(),
                    'next_po_units' => $r->next_po_incoming_units, 'days_out' => $daysOut, 'lost_units' => $units, 'contribution' => $context->contribution($r->asin),
                ],
                weightedExposure: $context->contributionOf($r->asin, $units),
                grossAtRisk: $context->wholesaleValue($r->asin, $units),
                urgency: round(max(0.0, min(1.0, 1 - $daysUntil / max(1, $p->stock_out_days))), 3),
                quality: $context->quality($r->asin), irreversibility: 0.8,
                sourceTable: 'stock_forecast', sourceId: (int) $r->id,
            );
        }

        return $signals;
    }
}
