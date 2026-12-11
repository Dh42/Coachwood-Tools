<?php

namespace App\Pricing\Retail\Crawl;

use RuntimeException;

/**
 * Costco.ca (the website, not the warehouses). Its search page is built in
 * the browser, so products are found in the sitemap the site publishes for
 * search engines: every product URL carries the product's name. Each of
 * our brands' product pages is then read for its schema.org data.
 *
 * The page's SKU is Costco's item number, the same number the hand-kept
 * Costco table uses, so MatchSuggester proposes the match a person already
 * verified there. Listings are "Costco", online, under this crawler's own
 * provider key, beside the hand-kept ones.
 *
 * Seen 2026-12-10: 18 BioSteel product URLs in the `_i_` sitemaps [A: all
 * products are in those]. The regular and sale price aren't told apart.
 */
final class CostcoCaCrawler extends RetailerCrawler
{
    public const KEY = 'costco_ca';

    private const SITEMAP_INDEX = 'https://www.costco.ca/sitemap_lw_index.xml';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Costco.ca';
    }

    public function collect(): array
    {
        $out = [];

        foreach ($this->productUrls() as $url) {
            $html = $this->pages->find($url);
            if ($html === null) {
                continue; // in the sitemap, no longer on the site
            }

            $product = JsonLdProduct::fromHtml($html);
            if ($product === null) {
                throw new RuntimeException("Costco.ca's product page has no product data this crawler can read: the page layout may have changed ({$url}).");
            }
            if (! $this->isOurBrand($product['brand']) || $product['sku'] === null || $product['price'] === null) {
                continue; // another brand with our name in its title, or a page with no online price
            }

            $out[$product['sku']] = ['listing' => $this->listing('Costco', $product['sku'], $product['name'], $product['url'] ?? $url, $product['gtin']),
                'regular_price' => $product['price'], 'promo_price' => null];
        }

        return array_values($out);
    }

    /** @return list<string> product pages whose URL names one of our brands */
    private function productUrls(): array
    {
        $sitemaps = array_values(array_filter(self::locations($this->pages->get(self::SITEMAP_INDEX)), fn (string $url) => (bool) preg_match('~_lw_i_~', $url)));
        if ($sitemaps === []) {
            throw new RuntimeException("Costco.ca's sitemap lists no product sitemaps: its layout may have changed.");
        }

        $urls = [];
        foreach ($sitemaps as $sitemap) {
            foreach (self::locations($this->pages->get($sitemap)) as $url) {
                foreach ($this->brands() as $brand) {
                    if (str_contains($url, '.product.') && stripos(rawurldecode($url), $brand) !== false) {
                        $urls[$url] = true;
                    }
                }
            }
        }

        return array_keys($urls);
    }

    /** @return list<string> */
    private static function locations(string $xml): array
    {
        preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~', $xml, $m);

        return array_map(fn (string $url) => html_entity_decode($url, ENT_QUOTES | ENT_XML1), $m[1]);
    }
}
