<?php

namespace App\Pricing\Alerts;

use App\Models\ScanRun;
use App\Services\PriceMonitor\Categorizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The daily price digest (spec 10.9; Phase 2 plan, step 7): the state view,
 * with how many days in a row each product has been in each category, plus
 * the price drops still open. It says which scan it used and whether that
 * scan was complete (the old email silently fell back to the last complete
 * run, Appendix B).
 */
final class Digest
{
    /** How many past scans are read for "days in a row". */
    public const LOOKBACK_RUNS = 30;

    /** Categories that matter in the digest, in the dashboard's order. */
    public const CATEGORIES = ['belowcost', 'nearcost', 'discounted', 'gap', 'slow', 'thirdparty', 'none'];

    /**
     * @return array{run: array{date: string, status: string, done: int, total: int}|null, complete_run: ?string,
     *     states: array<string, list<array{asin: string, sku: ?string, title: string, days: int}>>,
     *     open: list<array{title: string, asin: string, old: float, low: float, depth: float, since: string, days: int, match: string}>}
     */
    public static function build(): array
    {
        $runs = ScanRun::where('status', 'complete')->orderByDesc('run_date')->orderByDesc('id')->limit(self::LOOKBACK_RUNS)->get();
        $byRun = $runs->map(function (ScanRun $run) {
            $cats = [];
            foreach (Categorizer::loadProductsForRun($run) as $asin => $product) {
                $cats[$asin] = ['product' => $product, 'cats' => Categorizer::categoriesFor(Categorizer::computeFlags($product))];
            }

            return $cats;
        })->values();

        $states = [];
        foreach ($byRun->first() ?? [] as $asin => $row) {
            foreach (array_intersect(self::CATEGORIES, $row['cats']) as $cat) {
                $days = 0;
                foreach ($byRun as $runCats) {
                    if (! in_array($cat, $runCats[$asin]['cats'] ?? [], true)) {
                        break;
                    }
                    $days++;
                }
                $states[$cat][] = ['asin' => $asin, 'sku' => $row['product']['sku'], 'title' => $row['product']['title'], 'days' => $days];
            }
        }
        foreach ($states as &$rows) {
            usort($rows, fn ($a, $b) => [$b['days'], $a['title']] <=> [$a['days'], $b['title']]);
        }
        unset($rows);
        $ordered = [];
        foreach (self::CATEGORIES as $cat) {
            if (isset($states[$cat])) {
                $ordered[$cat] = $states[$cat];
            }
        }

        $open = DB::table('price_events')->join('products', 'products.id', '=', 'price_events.product_id')
            ->where('price_events.province_scope', 'ALL')->where('price_events.status', 'open')
            ->orderByDesc('price_events.depth_pct')
            ->get(['price_events.*', 'products.title', 'products.asin'])
            ->map(fn ($e) => [
                'title' => $e->title, 'asin' => $e->asin, 'old' => (float) $e->old_price, 'low' => (float) $e->new_price,
                'depth' => (float) $e->depth_pct, 'since' => CarbonImmutable::parse($e->first_new_observed_at)->format('M j'),
                'days' => (int) CarbonImmutable::parse($e->first_new_observed_at)->diffInDays(now(), true), 'match' => EventAlerts::matchLine($e),
            ])->all();

        return [
            'run' => EventAlerts::latestRun(),
            'complete_run' => $runs->first()?->run_date?->toDateString(),
            'states' => $ordered,
            'open' => $open,
        ];
    }
}
