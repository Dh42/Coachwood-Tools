<?php

namespace App\Pricing\Retail;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Writes retailer listings and their prices (spec 7.3, 7.4).
 *
 * - An automated source writes one row per price state: a price seen again
 *   moves the state's last_seen_at; a different price starts a new row. When
 *   a sale ends, the state that carried it gets its promo_end.
 * - A manual or imported entry is always its own row, with its evidence.
 */
final class RetailPriceStore
{
    private const LISTING_COLUMNS = ['retailer', 'channel', 'provider', 'retailer_product_id', 'url', 'title', 'sku', 'form', 'flavour', 'gtin',
        'unit_basis', 'units_per_pack', 'total_servings', 'total_volume_ml', 'net_weight_g', 'active'];

    /**
     * Inserts or updates a listing, keyed by provider, retailer, channel and
     * retailer_product_id. A listing with no product ID (a manual entry by
     * URL) is keyed by its URL.
     *
     * @param  array<string, mixed>  $listing
     */
    public function listing(array $listing): int
    {
        $listing['retailer_product_id'] ??= isset($listing['url']) && $listing['url'] !== '' ? 'url:'.substr(sha1((string) $listing['url']), 0, 24) : null;
        if (isset($listing['gtin'])) {
            $listing['gtin'] = mb_substr((string) $listing['gtin'], 0, 20);
        }
        $values = array_intersect_key($listing, array_flip(self::LISTING_COLUMNS));
        // A listing's details only change when the source gives them: a blank
        // field from a price-only entry doesn't wipe what was there.
        $values = array_filter($values, fn ($v) => $v !== null);

        $key = ['provider' => $listing['provider'], 'retailer' => $listing['retailer'], 'channel' => $listing['channel'], 'retailer_product_id' => $listing['retailer_product_id']];
        $existing = $key['retailer_product_id'] === null ? null : DB::table('retailer_listings')->where($key)->value('id');

        if ($existing !== null) {
            DB::table('retailer_listings')->where('id', $existing)->update($values + ['updated_at' => now()]);

            return (int) $existing;
        }

        return (int) DB::table('retailer_listings')->insertGetId($values + $key + ['active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * An automated source's current prices for a listing.
     *
     * @return string new or same
     */
    public function recordState(int $listingId, ?float $regular, ?float $promo, string $provider, string $evidenceType, CarbonInterface $at): string
    {
        $at = CarbonImmutable::instance($at);
        $latest = DB::table('retailer_price_observations')->where('retailer_listing_id', $listingId)->where('provider', $provider)
            ->orderByDesc('observed_at')->orderByDesc('id')->first();

        if ($latest !== null && self::same($latest->regular_price, $regular) && self::same($latest->promo_price, $promo)) {
            DB::table('retailer_price_observations')->where('id', $latest->id)->update(['last_seen_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => now()]);

            return 'same';
        }

        if ($latest !== null && $latest->promo_price !== null && $latest->promo_end === null) {
            DB::table('retailer_price_observations')->where('id', $latest->id)->update(['promo_end' => substr((string) $latest->last_seen_at, 0, 10), 'updated_at' => now()]);
        }

        // A sale that carries on at a new price keeps its start.
        $promoStart = $promo === null ? null : ($latest !== null && $latest->promo_price !== null && $latest->promo_end === null ? $latest->promo_start : $at->toDateString());

        DB::table('retailer_price_observations')->insert([
            'retailer_listing_id' => $listingId,
            'observed_at' => $at->format('Y-m-d H:i:s'),
            'last_seen_at' => $at->format('Y-m-d H:i:s'),
            'regular_price' => $regular,
            'promo_price' => $promo,
            'promo_start' => $promoStart,
            'provider' => $provider,
            'evidence_type' => $evidenceType,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return 'new';
    }

    /**
     * One price a person entered or imported.
     *
     * @param  array{observed_at: string, regular_price: ?float, promo_price?: ?float, promo_start?: ?string, promo_end?: ?string, region?: ?string, provider: string, evidence_type: string, evidence_url?: ?string, evidence_path?: ?string, entered_by?: ?int, note?: ?string}  $entry
     */
    public function recordEntry(int $listingId, array $entry): int
    {
        return (int) DB::table('retailer_price_observations')->insertGetId([
            'retailer_listing_id' => $listingId,
            'observed_at' => $entry['observed_at'],
            'last_seen_at' => $entry['observed_at'],
            'region' => $entry['region'] ?? null,
            'regular_price' => $entry['regular_price'],
            'promo_price' => $entry['promo_price'] ?? null,
            'promo_start' => $entry['promo_start'] ?? null,
            'promo_end' => $entry['promo_end'] ?? null,
            'provider' => $entry['provider'],
            'evidence_type' => $entry['evidence_type'],
            'evidence_url' => $entry['evidence_url'] ?? null,
            'evidence_path' => $entry['evidence_path'] ?? null,
            'entered_by' => $entry['entered_by'] ?? null,
            'note' => $entry['note'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Saves one Costco item: the warehouse listing and, when a Costco.ca price
     * is given, the online listing, each with its own price.
     *
     * @param  array{item_number: string, title: string, units_per_pack?: ?int, warehouse_regular: ?float, warehouse_promo?: ?float, promo_start?: ?string, promo_end?: ?string, costco_ca_price?: ?float, url?: ?string}  $item
     * @return int observations written
     */
    public function costcoItem(array $item, string $evidenceType, ?int $userId, string $observedAt): int
    {
        $base = ['retailer' => CostcoRetailPriceProvider::RETAILER, 'provider' => CostcoRetailPriceProvider::KEY, 'retailer_product_id' => $item['item_number'],
            'title' => $item['title'], 'units_per_pack' => $item['units_per_pack'] ?? null];
        $written = 0;

        if ($item['warehouse_regular'] !== null || ($item['warehouse_promo'] ?? null) !== null) {
            $id = $this->listing($base + ['channel' => 'warehouse']);
            $this->recordEntry($id, ['observed_at' => $observedAt, 'regular_price' => $item['warehouse_regular'], 'promo_price' => $item['warehouse_promo'] ?? null,
                'promo_start' => $item['promo_start'] ?? null, 'promo_end' => $item['promo_end'] ?? null,
                'provider' => CostcoRetailPriceProvider::KEY, 'evidence_type' => $evidenceType, 'entered_by' => $userId]);
            $written++;
        }

        if (($item['costco_ca_price'] ?? null) !== null) {
            $id = $this->listing($base + ['channel' => 'online', 'url' => $item['url'] ?? null]);
            $this->recordEntry($id, ['observed_at' => $observedAt, 'regular_price' => $item['costco_ca_price'],
                'provider' => CostcoRetailPriceProvider::KEY, 'evidence_type' => $evidenceType, 'evidence_url' => $item['url'] ?? null, 'entered_by' => $userId]);
            $written++;
        }

        return $written;
    }

    /**
     * The price a shopper paid at a moment: the promotion price while its
     * dates hold (or when it has none), otherwise the regular price.
     */
    public static function effectivePrice(object $observation, CarbonInterface $at): ?float
    {
        $day = $at->toDateString();
        $promo = $observation->promo_price;
        $start = $observation->promo_start === null ? null : substr((string) $observation->promo_start, 0, 10);
        $end = $observation->promo_end === null ? null : substr((string) $observation->promo_end, 0, 10);

        if ($promo !== null && ($start === null || $start <= $day) && ($end === null || $end >= $day)) {
            return (float) $promo;
        }

        return $observation->regular_price === null ? null : (float) $observation->regular_price;
    }

    private static function same(mixed $stored, ?float $value): bool
    {
        return $stored === null ? $value === null : ($value !== null && abs((float) $stored - $value) < 0.005);
    }
}
