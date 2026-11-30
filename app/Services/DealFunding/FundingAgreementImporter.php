<?php

namespace App\Services\DealFunding;

use App\Models\DealFundingAsk;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turns an Amazon MDF/Coop funding agreement ("Discount in Canadian Dollar"
 * per ASIN) into logged asks. The agreement has no deal price, so it's taken
 * from Price Monitor: the lowest Amazon.ca price seen during the event. An
 * ASIN is skipped, never guessed, when that price isn't clearly below the
 * last price seen before the event: Price Monitor checks every 2 hours, so a
 * short lightning deal can be missed, and calibrating against a non-deal
 * price would teach the guide a wrong margin.
 */
class FundingAgreementImporter
{
    /** The event low has to be at least this far under the pre-event price to count as the deal price. */
    public const MIN_PRICE_CUT = 0.03;

    /**
     * Pulls ASIN → funding pairs out of text pasted from the agreement PDF
     * (`1 B075TGNPY7 BioSteel … $6.52`, product names wrapping onto several
     * lines) or a plain two-column list (`B075TGNPY7 6.52`).
     *
     * @return array<string, float>
     */
    public function parse(string $text): array
    {
        // Plain "ASIN amount" lines → "ASIN $amount", so one scan handles both shapes.
        $text = preg_replace('/^\s*(B0[A-Z0-9]{8})[\s,;]+\$?\s*(\d+(?:\.\d+)?)\s*$/m', '$1 \$$2', $text);

        preg_match_all('/\b(B0[A-Z0-9]{8})\b|\$\s*(\d+(?:\.\d+)?)/', $text, $matches, PREG_SET_ORDER);

        $pairs = [];
        $current = null;
        foreach ($matches as $m) {
            if (($m[1] ?? '') !== '') {
                $current = $m[1];
            } elseif ($current !== null) {
                $pairs[$current] = (float) $m[2];
                $current = null;
            }
        }

        return $pairs;
    }

    /**
     * @param  array<string, float>  $pairs
     * @return array{imported: list<string>, skipped: array<string, string>}
     */
    public function import(array $pairs, string $eventName, Carbon $start, Carbon $end, ?int $userId): array
    {
        $products = DB::table('products')->whereIn('asin', array_keys($pairs))->get(['id', 'asin', 'cost'])->keyBy('asin');
        $imported = [];
        $skipped = [];

        foreach ($pairs as $asin => $funding) {
            $product = $products->get($asin);
            if ($product === null) {
                $skipped[$asin] = __('not in the product catalog');

                continue;
            }
            if ($product->cost === null) {
                $skipped[$asin] = __('no Amazon cost on file');

                continue;
            }
            if (DealFundingAsk::where('asin', $asin)->where('event_name', $eventName)->whereDate('event_date', $start)->exists()) {
                $skipped[$asin] = __('already logged for this event');

                continue;
            }

            $amazonChecks = fn () => DB::table('price_observations')->where('product_id', $product->id)->where('seller', 'Amazon.ca')->whereNotNull('price');
            $dealPrice = $amazonChecks()->whereBetween('observed_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])->min('price');
            $before = $amazonChecks()->where('observed_at', '<', $start->copy()->startOfDay())->orderByDesc('observed_at')->value('price');

            if ($dealPrice === null) {
                $skipped[$asin] = __('Price Monitor saw no Amazon.ca price during the event');

                continue;
            }
            if ($before === null || (float) $dealPrice > (float) $before * (1 - self::MIN_PRICE_CUT)) {
                $skipped[$asin] = __('no clear price cut seen (event low $:low vs. $:before before) — log it by hand if you know the deal price', ['low' => number_format((float) $dealPrice, 2), 'before' => $before === null ? '?' : number_format((float) $before, 2)]);

                continue;
            }

            DealFundingAsk::create([
                'asin' => $asin,
                'event_name' => $eventName,
                'event_date' => $start->toDateString(),
                'deal_price' => $dealPrice,
                'funding_per_unit' => $funding,
                'cost_at_time' => $product->cost,
                'notes' => __('Imported from agreement; deal price = lowest Amazon.ca price Price Monitor saw :from–:to', ['from' => $start->toDateString(), 'to' => $end->toDateString()]),
                'created_by' => $userId,
            ]);
            $imported[] = $asin;
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }
}
