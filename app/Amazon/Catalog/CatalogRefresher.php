<?php

namespace App\Amazon\Catalog;

use Illuminate\Support\Facades\DB;

/**
 * Keeps `catalog_asins` up to date: every ASIN any source has returned,
 * with or without a product row (spec 7.3 and 12.3; Phase 1 plan, default
 * 1). The old importer skipped ASINs with no vendor SKU, so they were
 * invisible. One query per source, never one per ASIN.
 */
final class CatalogRefresher
{
    /** @return array{asins: int, new: int, untracked: int} */
    public function refresh(): array
    {
        $seen = [];
        $note = function (string $source, iterable $rows) use (&$seen) {
            foreach ($rows as $r) {
                if (! $r->asin) {
                    continue;
                }
                $first = substr((string) $r->first_seen, 0, 19);
                $last = substr((string) $r->last_seen, 0, 19);
                $s = $seen[$r->asin] ?? ['first' => $first, 'last' => $last, 'sources' => []];
                $s['first'] = min($s['first'], $first);
                $s['last'] = max($s['last'], $last);
                $s['sources'][$source] = substr($last, 0, 10);
                $seen[$r->asin] = $s;
            }
        };

        $note('sales', DB::table('amazon_asin_daily_facts')->where(fn ($q) => $q->whereNotNull('ordered_units')->orWhereNotNull('shipped_units'))
            ->groupBy('asin')->selectRaw('asin, MIN(fact_date) AS first_seen, MAX(fact_date) AS last_seen')->get());
        $note('sales', DB::table('amazon_sales_period_reports')->groupBy('asin')->selectRaw('asin, MIN(period_start) AS first_seen, MAX(period_end) AS last_seen')->get());
        $note('inventory', DB::table('amazon_asin_daily_facts')->whereNotNull('sellable_on_hand_units')
            ->groupBy('asin')->selectRaw('asin, MIN(fact_date) AS first_seen, MAX(fact_date) AS last_seen')->get());
        $note('forecast', DB::table('amazon_forecast_vintages')->groupBy('asin')->selectRaw('asin, MIN(generation_date) AS first_seen, MAX(generation_date) AS last_seen')->get());
        $note('purchase_orders', DB::table('amazon_po_lines')->whereNotNull('order_date')->groupBy('asin')->selectRaw('asin, MIN(order_date) AS first_seen, MAX(order_date) AS last_seen')->get());
        $note('price_monitor', DB::table('price_observations')->join('products', 'products.id', '=', 'price_observations.product_id')
            ->groupBy('products.asin')->selectRaw('products.asin AS asin, MIN(price_observations.observed_at) AS first_seen, MAX(price_observations.observed_at) AS last_seen')->get());
        $note('products', DB::table('products')->selectRaw('asin, COALESCE(created_at, updated_at) AS first_seen, COALESCE(updated_at, created_at) AS last_seen')->get());

        $products = DB::table('products')->get(['id', 'asin', 'active'])->keyBy('asin');
        $existing = DB::table('catalog_asins')->get()->keyBy('asin');
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        foreach ($seen as $asin => $s) {
            $product = $products[$asin] ?? null;
            $old = $existing[$asin] ?? null;
            $first = $old?->first_seen_at && (string) $old->first_seen_at < $s['first'] ? (string) $old->first_seen_at : $s['first'];
            $rows[] = [
                'asin' => $asin,
                'product_id' => $product?->id,
                'lifecycle_status' => $product === null ? 'untracked' : ($product->active ? 'active' : 'inactive'),
                'first_seen_at' => $first ?: null,
                'last_seen_at' => $s['last'] ?: null,
                'sources_json' => json_encode($s['sources']),
                'created_at' => $old->created_at ?? $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('catalog_asins')->upsert($chunk, ['asin'], ['product_id', 'lifecycle_status', 'first_seen_at', 'last_seen_at', 'sources_json', 'updated_at']);
        }

        return [
            'asins' => count($rows),
            'new' => count(array_diff(array_keys($seen), $existing->keys()->all())),
            'untracked' => count(array_filter($rows, fn ($r) => $r['lifecycle_status'] === 'untracked')),
        ];
    }
}
