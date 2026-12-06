<?php

namespace App\Pricing\Retail;

use Illuminate\Support\Facades\DB;

/**
 * Suggests probable exact matches for a person to review (spec 10.5): a
 * listing whose SKU equals a product's SKU, or whose barcode equals the GTIN
 * in an ASIN's current unit spec. Nothing suggested here is used in
 * attribution until a person verifies it. A pair that already has a match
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

        $added = 0;
        $listings = DB::table('retailer_listings')->where('active', true)
            ->where(fn ($q) => $q->whereNotNull('sku')->orWhereNotNull('gtin'))->get(['id', 'sku', 'gtin']);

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

            foreach ($candidates as $productId => $by) {
                if (isset($existing[$productId.'|'.$listing->id])) {
                    continue;
                }
                DB::table('retailer_product_matches')->insert([
                    'product_id' => $productId, 'retailer_listing_id' => $listing->id, 'equivalence_type' => 'exact',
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
