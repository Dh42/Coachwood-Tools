<?php

namespace App\Incidents\Rules;

use App\Incidents\Context;
use App\Incidents\Signal;
use Illuminate\Support\Facades\DB;

/**
 * Amazon price event (spec 11.1): an all-provinces Amazon.ca price drop
 * that Pricing Intelligence raised an alert for, still open. One province's
 * drop isn't one, as in the price digest and the Net PPM watchlist. Its gross figure is Amazon's
 * retail sales over the next 4 weeks at the new price. There's no weighted
 * figure: Amazon's price isn't BioSteel's loss. The margin Amazon gives up
 * (its PPM impact) is in the evidence.
 */
final class PriceEventRule implements Rule
{
    public function key(): string
    {
        return 'price_event';
    }

    public function label(): string
    {
        return 'Amazon price event';
    }

    public function version(): string
    {
        return 'price_event@1';
    }

    public function needsCompleteSales(): bool
    {
        return false;
    }

    public function evaluate(Context $context): array
    {
        $signals = [];
        $events = DB::table('price_events')->join('products', 'products.id', '=', 'price_events.product_id')
            ->where('price_events.status', 'open')->where('price_events.alert', true)->where('price_events.province_scope', 'ALL')->where('products.active', true)
            ->orderBy('price_events.id')->get(['price_events.*', 'products.asin']);
        foreach ($events as $e) {
            $units = $context->expectedRetailUnits($e->asin, 4);
            $price = (float) ($e->current_price ?? $e->new_price);
            $drop = max(0.0, (float) $e->old_price - $price);
            $signals[] = new Signal(
                type: $this->key(), key: 'price_event:'.$e->id, asin: $e->asin,
                summary: sprintf('Amazon.ca price down %.1f%%, $%.2f to $%.2f in every province, since %s.', (float) $e->depth_pct, (float) $e->old_price, $price,
                    substr((string) $e->first_new_observed_at, 0, 10)),
                evidence: [
                    'price_event_id' => $e->id, 'province_scope' => $e->province_scope, 'old_price' => (float) $e->old_price, 'current_price' => $price,
                    'depth_pct' => (float) $e->depth_pct, 'since' => $e->first_new_observed_at, 'classification' => $e->classification,
                    'expected_retail_units_4w' => $units, 'demand_run_id' => $context->demandRun()?->id,
                    'amazon_margin_impact_4w' => $units === null ? null : round($units * $drop, 2),
                ],
                grossAtRisk: $units === null ? null : round($units * $price, 2),
                urgency: 0.5, quality: $units === null ? 0.5 : 1.0, irreversibility: 0.3,
                sourceTable: 'price_events', sourceId: (int) $e->id,
            );
        }

        return $signals;
    }
}
