<?php

namespace App\Pricing\Offers;

use App\Services\Amazon\SpApiClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Other sellers on BioSteel's Amazon.ca listings (spec 10.2; Phase 2 plan,
 * step 5; decision 2026-11-29: seller IDs only, no names). Reads every offer
 * on each listing from getItemOffers with the seller token and stores one
 * row per offer, or one row with no seller when a listing has none. Reads
 * only; nothing on Amazon changes.
 *
 * 0.5 requests a second [D], so a pause between calls. A 429 waits and tries
 * once more; any other failure skips that listing and is counted.
 */
final class OfferCollector
{
    public const AMAZON_CA = 'A2EUQ1WTGCTBG2';

    public function __construct(private readonly SpApiClient $client) {}

    /**
     * @param  iterable<object{id: int, asin: string}>  $products
     * @return array{listings: int, offers: int, failed: int, failures: array<string, list<string>>}
     */
    public function collect(iterable $products): array
    {
        // failures: the reason (HTTP status and Amazon's error code) => the ASINs it hit
        $report = ['listings' => 0, 'offers' => 0, 'failed' => 0, 'failures' => []];
        $first = true;

        foreach ($products as $product) {
            if (! $first) {
                Sleep::for((int) config('pricing.offers_pause_ms'))->milliseconds();
            }
            $first = false;

            $response = $this->fetch($product->asin);
            if ($response === null || $response['status'] !== 200) {
                $report['failed']++;
                $reason = $response === null ? 'no response' : 'HTTP '.$response['status'].(isset($response['body']['errors'][0]['code']) ? ' '.$response['body']['errors'][0]['code'] : '');
                $report['failures'][$reason][] = $product->asin;

                continue;
            }

            $rows = self::rows((int) $product->id, $product->asin, $response['body']['payload'] ?? [], now()->format('Y-m-d H:i:s'));
            DB::table('offer_observations')->insert($rows);
            $report['listings']++;
            $report['offers'] += count(array_filter($rows, fn ($row) => $row['seller_id'] !== null));
        }

        return $report;
    }

    /** @return ?array{status: int, body: ?array} */
    private function fetch(string $asin): ?array
    {
        try {
            $response = $this->client->getItemOffers($asin, self::AMAZON_CA);
            if ($response['status'] === 429) {
                Sleep::for(5)->seconds();
                $response = $this->client->getItemOffers($asin, self::AMAZON_CA);
            }

            return $response;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The rows for one listing's payload.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public static function rows(int $productId, string $asin, array $payload, string $observedAt): array
    {
        $base = [
            'product_id' => $productId,
            'asin' => $asin,
            'observed_at' => $observedAt,
            'offers_status' => substr((string) ($payload['status'] ?? 'Unknown'), 0, 24),
            'total_offer_count' => isset($payload['Summary']['TotalOfferCount']) ? (int) $payload['Summary']['TotalOfferCount'] : null,
        ];
        $offers = $payload['Offers'] ?? [];

        if ($offers === []) {
            return [$base + ['seller_id' => null, 'is_amazon' => false, 'price' => null, 'shipping' => null, 'fulfilment' => null, 'is_buy_box_winner' => false, 'is_featured_merchant' => false]];
        }

        return array_map(fn (array $offer) => $base + [
            'seller_id' => substr((string) ($offer['SellerId'] ?? ''), 0, 32) ?: null,
            'is_amazon' => ($offer['SellerId'] ?? null) === config('pricing.amazon_seller_id'),
            'price' => $offer['ListingPrice']['Amount'] ?? null,
            'shipping' => $offer['Shipping']['Amount'] ?? null,
            'fulfilment' => ($offer['IsFulfilledByAmazon'] ?? false) ? 'FBA' : 'merchant',
            'is_buy_box_winner' => (bool) ($offer['IsBuyBoxWinner'] ?? false),
            'is_featured_merchant' => (bool) ($offer['IsFeaturedMerchant'] ?? false),
        ], $offers);
    }
}
