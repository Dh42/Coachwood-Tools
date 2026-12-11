<?php

namespace App\Pricing\Retail\Crawl;

use App\Pricing\Retail\RetailPriceProvider;

/**
 * A retailer price source that reads the retailer's public site (decision
 * 2026-12-10, replacing D1's "no automated collection"). Each finds our
 * brands' products on its own, so a product the retailer adds becomes a
 * listing on the next run and waits under Matches for a person.
 *
 * To add a retailer: one class that extends this, and its line in
 * pricing.crawl.retailers.
 */
abstract class RetailerCrawler implements RetailPriceProvider
{
    public function __construct(protected readonly PageFetcher $pages) {}

    public function evidenceType(): string
    {
        return 'page';
    }

    /** @return list<string> our brand names, as the retailer shows them */
    protected function brands(): array
    {
        return (array) config('pricing.crawl.brands');
    }

    protected function isOurBrand(?string $brand): bool
    {
        return in_array(mb_strtolower(trim((string) $brand)), array_map('mb_strtolower', $this->brands()), true);
    }

    /** @return array<string, mixed> */
    protected function listing(string $retailer, string $productId, string $title, ?string $url, ?string $gtin = null): array
    {
        return ['retailer' => $retailer, 'channel' => 'online', 'provider' => $this->key(), 'retailer_product_id' => mb_substr($productId, 0, 80),
            'url' => $url, 'title' => mb_substr($title, 0, 255), 'gtin' => $gtin];
    }
}
