<?php

namespace App\Services\PriceMonitor;

use App\Models\ScanRun;

/**
 * Shared between price-monitor:near-cost-alert (the real scheduled send)
 * and the Alert Settings "Send Test" action, so a test send previews
 * exactly what the real run would produce — not a second, possibly
 * drifted, copy of the matching logic.
 */
final class AlertMatcher
{
    public static function latestCompletedRun(): ?ScanRun
    {
        return ScanRun::where('status', 'complete')->orderByDesc('run_date')->orderByDesc('id')->first();
    }

    /**
     * Every product currently in at least one of the given categories,
     * grouped by category (a product can appear under more than one), in
     * Categorizer::TREND_CATEGORIES display order.
     *
     * @param  array<int, string>  $categories
     * @return array<string, array<int, array{asin: string, sku: string, avg_price: ?float, cost: ?float}>>
     */
    public static function matchedProductsByCategory(ScanRun $run, array $categories): array
    {
        $grouped = [];

        foreach (Categorizer::loadProductsForRun($run) as $product) {
            $flags = Categorizer::computeFlags($product);
            $matched = array_intersect(Categorizer::categoriesFor($flags), $categories);

            if (empty($matched)) {
                continue;
            }

            $prices = array_values(array_filter(array_map(
                fn ($cell) => $cell['status'] !== 'blocked' ? $cell['price'] : null,
                $product['cells']
            ), fn ($price) => $price !== null));
            $avgPrice = count($prices) > 0 ? array_sum($prices) / count($prices) : null;

            foreach ($matched as $category) {
                $grouped[$category][] = [
                    'asin' => $product['asin'],
                    'sku' => $product['sku'],
                    'avg_price' => $avgPrice,
                    'cost' => $product['cost'],
                ];
            }
        }

        $ordered = [];
        foreach (array_keys(Categorizer::TREND_CATEGORIES) as $key) {
            if (isset($grouped[$key])) {
                $ordered[$key] = $grouped[$key];
            }
        }

        return $ordered;
    }
}
