<?php

namespace App\Incidents\Rules;

use App\Incidents\Context;
use App\Incidents\Signal;
use Illuminate\Support\Facades\DB;

/**
 * Other-seller displacement (spec 11.1): on the latest offers check of the
 * last 7 days, another seller's landed price is at least undercut_pct under
 * Amazon's, or Amazon has no offer at all. Amazon may stop ordering while it
 * can't sell, so the money is the expected wholesale units over the
 * exposure window, at cost (gross) and at contribution × a probability
 * (weighted).
 */
final class OtherSellerRule implements Rule
{
    public function key(): string
    {
        return 'other_seller';
    }

    public function label(): string
    {
        return 'Other-seller displacement';
    }

    public function version(): string
    {
        return 'other_seller@1';
    }

    public function needsCompleteSales(): bool
    {
        return false;
    }

    public function evaluate(Context $context): array
    {
        $p = $context->params;
        $since = $context->today->subDays(7)->startOfDay();
        $latest = DB::table('offer_observations')->where('observed_at', '>=', $since)->groupBy('asin')->selectRaw('asin, MAX(observed_at) AS at')->get();
        $signals = [];
        foreach ($latest as $l) {
            if ($context->product($l->asin) === null) {
                continue;
            }
            $rows = DB::table('offer_observations')->where('asin', $l->asin)->where('observed_at', $l->at)->get();
            if ($rows->every(fn ($r) => $r->price === null && $r->seller_id === null)) {
                continue; // nothing listed at all: not a displacement
            }
            $amazon = $rows->first(fn ($r) => (bool) $r->is_amazon && $r->price !== null);
            $others = $rows->filter(fn ($r) => ! $r->is_amazon && $r->price !== null)
                ->map(fn ($r) => ['seller_id' => $r->seller_id, 'landed' => round((float) $r->price + (float) $r->shipping, 2), 'buy_box' => (bool) $r->is_buy_box_winner])
                ->sortBy('landed')->values();
            $cheapest = $others->first();
            $amazonPrice = $amazon === null ? null : round((float) $amazon->price + (float) $amazon->shipping, 2);

            if ($amazon === null) {
                $summary = 'Amazon has no offer on its own listing'.($cheapest ? sprintf('; the cheapest other seller is at $%.2f.', $cheapest['landed']) : '.');
            } elseif ($cheapest !== null && $cheapest['landed'] <= $amazonPrice * (1 - $p->undercut_pct / 100)) {
                $summary = sprintf('Another seller is at $%.2f, %.1f%% under Amazon\'s $%.2f.', $cheapest['landed'], (1 - $cheapest['landed'] / $amazonPrice) * 100, $amazonPrice);
            } else {
                continue;
            }

            $units = $context->expectedWholesaleUnits($l->asin, $context->today, $context->today->addDays($p->exposure_window_days));
            $signals[] = new Signal(
                type: $this->key(), key: 'other_seller:'.$l->asin, asin: $l->asin, summary: $summary,
                evidence: [
                    'observed_at' => $l->at, 'amazon_landed' => $amazonPrice, 'other_offers' => $others->take(5)->all(),
                    'expected_wholesale_units' => $units, 'window_days' => $p->exposure_window_days, 'po_run_id' => $context->poRun()?->id,
                    'contribution' => $context->contribution($l->asin), 'probability' => $p->other_seller_probability,
                ],
                weightedExposure: $context->contributionOf($l->asin, $units, $p->other_seller_probability),
                grossAtRisk: $context->wholesaleValue($l->asin, $units),
                urgency: $amazon === null ? 0.8 : 0.6, quality: $context->quality($l->asin), irreversibility: 0.4,
                sourceTable: 'offer_observations', sourceId: (int) $rows->first()->id,
            );
        }

        return $signals;
    }
}
