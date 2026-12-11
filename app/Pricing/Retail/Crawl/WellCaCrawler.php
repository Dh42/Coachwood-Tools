<?php

namespace App\Pricing\Retail\Crawl;

use RuntimeException;

/**
 * Well.ca. One page per brand (`/brand/<name>.html`) lists every product
 * with its price, so a run is one request and robots.txt. Seen 2026-12-10:
 * the BioSteel page held all 32 products with no second page [A: a longer
 * list may page].
 *
 * The page gives no barcode and the SKU is Well.ca's own number, so
 * matches are made by hand. A sale isn't marked apart from the regular
 * price: the price read is what a shopper pays.
 */
final class WellCaCrawler extends RetailerCrawler
{
    public const KEY = 'wellca';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Well.ca';
    }

    public function collect(): array
    {
        $out = [];

        foreach ($this->brands() as $brand) {
            $html = $this->pages->find('https://well.ca/brand/'.rawurlencode(mb_strtolower($brand)).'.html');
            if ($html === null) {
                continue; // Well.ca doesn't carry this brand
            }

            $found = $this->products($html);
            if ($found === []) {
                throw new RuntimeException("Well.ca's {$brand} page has no products this crawler can read: the page layout may have changed.");
            }
            $out += $found;
        }

        return array_values($out);
    }

    /** @return array<string, array{listing: array<string, mixed>, regular_price: ?float, promo_price: ?float}> by Well.ca product number */
    private function products(string $html): array
    {
        $out = [];

        foreach (array_slice(preg_split('~<div class="product-item product-id-~', $html) ?: [], 1) as $block) {
            if (! preg_match('~productList\.add\(\s*(\{.*?\})\s*,~s', $block, $m) || ! is_array($item = json_decode($m[1], true))) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            $price = is_numeric($item['price'] ?? null) ? round((float) $item['price'], 2) : null;
            if ($id === '' || $price === null || $price <= 0 || ! $this->isOurBrand($item['brand'] ?? null)) {
                continue;
            }

            preg_match('~href="(https://well\.ca/products/[^"]+)"~', $block, $link);
            preg_match('~class="product_grid_info_subtitle">([^<]*)<~', $block, $size);
            $title = trim((string) $item['name']).(trim($size[1] ?? '') !== '' ? ' – '.trim(html_entity_decode($size[1])) : '');

            $out[$id] = ['listing' => $this->listing('Well.ca', $id, $title, $link[1] ?? null), 'regular_price' => $price, 'promo_price' => null];
        }

        return $out;
    }
}
