<?php

namespace App\Pricing\Retail;

use App\Pricing\Retail\Crawl\CostcoCaCrawler;
use Illuminate\Support\Facades\DB;

/**
 * Suggests probable exact matches for a person to review (spec 10.5): a
 * listing whose SKU equals a product's SKU, or whose barcode equals the GTIN
 * in an ASIN's current unit spec. Nothing suggested here is used in
 * attribution until a person verifies it. A Costco.ca listing read by the
 * crawler is also suggested for the product its item number is already
 * matched to in the hand-kept Costco table. A pair that already has a match
 * row, rejected included, is never suggested again.
 */
final class MatchSuggester
{
    /** @return int suggestions added */
    public function run(): int
    {
        $products = DB::table('products')->whereNotNull('sku')->where('sku', '!=', '')->get(['id', 'sku'])
            ->groupBy(fn ($p) => mb_strtolower(trim((string) $p->sku)));
        $byGtin = DB::table('product_unit_specs')
            ->join('products', 'products.asin', '=', 'product_unit_specs.asin')
            ->whereNull('product_unit_specs.valid_to')->whereNotNull('product_unit_specs.gtin')
            ->get(['products.id', 'product_unit_specs.gtin'])
            ->groupBy(fn ($r) => self::digits((string) $r->gtin));
        $existing = DB::table('retailer_product_matches')->get(['product_id', 'retailer_listing_id'])
            ->mapWithKeys(fn ($m) => [$m->product_id.'|'.$m->retailer_listing_id => true]);

        // Costco item number => the matches a person verified on the hand-kept table.
        $costco = DB::table('retailer_product_matches')
            ->join('retailer_listings', 'retailer_listings.id', '=', 'retailer_product_matches.retailer_listing_id')
            ->where('retailer_listings.provider', CostcoRetailPriceProvider::KEY)
            ->where('retailer_product_matches.match_status', 'verified')->whereNull('retailer_product_matches.valid_to')
            ->get(['retailer_listings.retailer_product_id as item', 'retailer_product_matches.product_id', 'retailer_product_matches.equivalence_type'])
            ->groupBy('item');

        $added = 0;
        $listings = DB::table('retailer_listings')->where('active', true)
            ->where(fn ($q) => $q->whereNotNull('sku')->orWhereNotNull('gtin')->orWhere('provider', CostcoCaCrawler::KEY))
            ->get(['id', 'sku', 'gtin', 'provider', 'retailer_product_id']);

        foreach ($listings as $listing) {
            $candidates = [];
            foreach ($products[mb_strtolower(trim((string) $listing->sku))] ?? [] as $p) {
                $candidates[$p->id] = 'sku';
            }
            $gtin = self::digits((string) $listing->gtin);
            if ($gtin !== '') {
                foreach ($byGtin[$gtin] ?? [] as $p) {
                    $candidates[$p->id] ??= 'gtin';
                }
            }

            $types = [];
            if ($listing->provider === CostcoCaCrawler::KEY) {
                foreach ($costco[$listing->retailer_product_id] ?? [] as $match) {
                    $candidates[$match->product_id] ??= 'costco';
                    $types[$match->product_id] = $match->equivalence_type;
                }
            }

            foreach ($candidates as $productId => $by) {
                if (isset($existing[$productId.'|'.$listing->id])) {
                    continue;
                }
                DB::table('retailer_product_matches')->insert([
                    'product_id' => $productId, 'retailer_listing_id' => $listing->id, 'equivalence_type' => $by === 'costco' ? ($types[$productId] ?? 'exact') : 'exact',
                    'match_status' => 'probable', 'suggested_by' => $by, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $existing[$productId.'|'.$listing->id] = true;
                $added++;
            }
        }

        return $added;
    }

    /** GTINs compare on their digits, with leading zeros dropped (a UPC-A is a GTIN-14 with two). */
    private static function digits(string $gtin): string
    {
        return ltrim((string) preg_replace('/\D/', '', $gtin), '0');
    }
}
