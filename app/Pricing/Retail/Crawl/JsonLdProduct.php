<?php

namespace App\Pricing\Retail\Crawl;

/**
 * The schema.org Product a shop's page publishes for search engines
 * (`<script type="application/ld+json">`): name, SKU, barcode, brand and
 * the offer's price. Most shops publish one, so a new retailer's crawler
 * usually needs only to know where its product pages are.
 */
final class JsonLdProduct
{
    /** @return ?array{name: string, sku: ?string, gtin: ?string, brand: ?string, price: ?float, url: ?string} */
    public static function fromHtml(string $html): ?array
    {
        preg_match_all('~<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>~is', $html, $blocks);

        foreach ($blocks[1] as $block) {
            $data = json_decode(trim($block), true);
            if (! is_array($data)) {
                continue;
            }
            foreach (self::nodes($data) as $node) {
                if (in_array('Product', (array) ($node['@type'] ?? []), true) && filled($node['name'] ?? null)) {
                    return self::product($node);
                }
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> the block's objects, whether it is one, a list or an @graph */
    private static function nodes(array $data): array
    {
        if (isset($data['@graph']) && is_array($data['@graph'])) {
            return array_values(array_filter($data['@graph'], 'is_array'));
        }

        return array_is_list($data) ? array_values(array_filter($data, 'is_array')) : [$data];
    }

    /** @param  array<string, mixed>  $node */
    private static function product(array $node): array
    {
        $offers = $node['offers'] ?? [];
        $offer = is_array($offers) && array_is_list($offers) ? ($offers[0] ?? []) : $offers;
        $price = is_array($offer) ? ($offer['price'] ?? $offer['lowPrice'] ?? null) : null;
        $brand = $node['brand'] ?? null;
        $gtin = null;
        foreach (['gtin', 'gtin13', 'gtin12', 'gtin14', 'gtin8'] as $key) {
            $gtin ??= self::text($node[$key] ?? null);
        }

        return [
            'name' => html_entity_decode(trim((string) $node['name']), ENT_QUOTES | ENT_HTML5),
            'sku' => self::text($node['sku'] ?? null),
            'gtin' => $gtin,
            'brand' => self::text(is_array($brand) ? ($brand['name'] ?? null) : $brand),
            'price' => is_numeric($price) && (float) $price > 0 ? round((float) $price, 2) : null,
            'url' => self::text($node['url'] ?? (is_array($offer) ? ($offer['url'] ?? null) : null)),
        ];
    }

    private static function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
