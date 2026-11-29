<?php

namespace App\Amazon\Catalog;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One row per ASIN from every source, and where it is missing (spec 12.3).
 * Read-only; the rows come from catalog_asins (catalog:refresh), products,
 * the latest Amazon forecast, the last 90 days of sales, unit specs and the
 * product-line groups.
 */
final class CatalogReconciliation
{
    public const FLAGS = [
        'active_no_forecast' => 'Active, but not in Amazon\'s latest forecast',
        'forecast_not_tracked' => 'In Amazon\'s forecast, but not an active product',
        'selling_not_in_catalog' => 'Selling, but no product or vendor SKU',
        'missing_unit_spec' => 'No unit spec',
        'missing_family' => 'No product family',
        'missing_cost' => 'No cost or COGS',
    ];

    /** Badge text for the table; the full wording is the badge's title. */
    public const SHORT = [
        'active_no_forecast' => 'Not in forecast',
        'forecast_not_tracked' => 'Forecast, not active',
        'selling_not_in_catalog' => 'No product or SKU',
        'missing_unit_spec' => 'No unit spec',
        'missing_family' => 'No family',
        'missing_cost' => 'No cost or COGS',
    ];

    public const SALES_DAYS = 90;

    /** @return Collection<int, object> */
    public function rows(): Collection
    {
        $products = DB::table('products')->get(['id', 'asin', 'sku', 'title', 'active', 'cost', 'cogs'])->keyBy('asin');
        $catalog = DB::table('catalog_asins')->get()->keyBy('asin');

        $latestGeneration = DB::table('amazon_forecast_vintages')->max('generation_date');
        $inForecast = $latestGeneration === null ? collect() : DB::table('amazon_forecast_vintages')->where('generation_date', $latestGeneration)->distinct()->pluck('asin')->flip();
        $since = CarbonImmutable::today()->subDays(self::SALES_DAYS)->format('Y-m-d');
        // Daily facts where they exist; Amazon's weekly report for ASINs without any (before the first daily pulls).
        $selling = DB::table('amazon_sales_period_reports')->where('period_type', 'week')->where('period_start', '>=', $since)
            ->groupBy('asin')->selectRaw('asin, SUM(ordered_units) AS units')->pluck('units', 'asin')
            ->replace(DB::table('amazon_asin_daily_facts')->where('fact_date', '>=', $since)->whereNotNull('ordered_units')
                ->groupBy('asin')->selectRaw('asin, SUM(ordered_units) AS units')->pluck('units', 'asin'));
        $specs = DB::table('product_unit_specs')->whereNull('valid_to')->get()->keyBy('asin');
        $familyDimension = DB::table('product_group_dimensions')->where('slug', config('catalog.family_dimension'))->value('id');
        $families = $familyDimension === null ? collect() : DB::table('product_group_members')
            ->join('product_groups', 'product_groups.id', '=', 'product_group_members.group_id')
            ->where('product_groups.dimension_id', $familyDimension)->pluck('product_groups.name', 'product_group_members.asin');

        $asins = $products->keys()->merge($catalog->keys())->merge($inForecast->keys())->unique()->sort()->values();

        return $asins->map(function (string $asin) use ($products, $catalog, $inForecast, $selling, $specs, $families, $latestGeneration) {
            $p = $products[$asin] ?? null;
            $c = $catalog[$asin] ?? null;
            $spec = $specs[$asin] ?? null;
            $active = (bool) ($p?->active ?? false);
            $units = $selling[$asin] ?? null;

            $flags = array_keys(array_filter([
                'active_no_forecast' => $active && $latestGeneration !== null && ! isset($inForecast[$asin]),
                'forecast_not_tracked' => isset($inForecast[$asin]) && ! $active,
                'selling_not_in_catalog' => (float) $units > 0 && ($p === null || blank($p->sku)),
                'missing_unit_spec' => $active && ($spec === null || $spec->unit_basis === null || $spec->units_per_pack === null),
                'missing_family' => $active && ! isset($families[$asin]),
                'missing_cost' => $active && ($p->cost === null || $p->cogs === null),
            ]));

            return (object) [
                'asin' => $asin,
                'product_id' => $p?->id,
                'title' => $p?->title,
                'sku' => $p?->sku,
                'status' => $p === null ? 'untracked' : ($active ? 'active' : 'inactive'),
                'family' => $families[$asin] ?? null,
                'spec' => $spec,
                'units_90d' => $units === null ? null : (int) $units,
                'in_forecast' => isset($inForecast[$asin]),
                'sources' => json_decode((string) ($c->sources_json ?? '[]'), true) ?: [],
                'first_seen_at' => $c->first_seen_at ?? null,
                'last_seen_at' => $c->last_seen_at ?? null,
                'flags' => $flags,
            ];
        });
    }
}
