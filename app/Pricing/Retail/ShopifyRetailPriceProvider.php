<?php

namespace App\Pricing\Retail;

use App\Services\CombinedShipping\ShopifyGraphQlClient;
use RuntimeException;

/**
 * BioSteel's own Shopify store (spec 10.4; Phase 2 plan answer: BioSteel
 * only for now). Read-only: every active product's variants with their price,
 * compare-at price, SKU and barcode, through the store's existing GraphQL
 * client and token (brand BS).
 *
 * A variant on sale (compare-at above price) has its compare-at as the
 * regular price and its price as the promotion price.
 *
 * [A] read_products: the Team Sponsorship stock card reads variants with the
 * same token, so it is assumed. An access error is raised with Shopify's own
 * message, so the scheduler's failure email says what's missing.
 */
final class ShopifyRetailPriceProvider implements RetailPriceProvider
{
    public const KEY = 'shopify_bs';

    public const RETAILER = 'BioSteel Shopify';

    private const QUERY = <<<'GQL'
        query RetailPrices($after: String) {
          products(first: 50, after: $after, query: "status:active") {
            pageInfo { hasNextPage endCursor }
            nodes {
              id title onlineStoreUrl
              variants(first: 100) { nodes { id title sku barcode price compareAtPrice } }
            }
          }
        }
        GQL;

    public function __construct(private readonly ?ShopifyGraphQlClient $client = null) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return self::RETAILER;
    }

    public function evidenceType(): string
    {
        return 'api';
    }

    public function collect(): array
    {
        $client = $this->client ?? new ShopifyGraphQlClient('BS');
        $client->ensureConfigured();
        $out = [];
        $after = null;

        do {
            $result = $client->query(self::QUERY, ['after' => $after]);
            if (! empty($result['errors']) || ($result['status'] ?? 200) >= 400 || ! isset($result['data']['products'])) {
                $message = collect($result['errors'] ?? [])->map(fn ($e) => is_array($e) ? ($e['message'] ?? json_encode($e)) : (string) $e)->implode('; ');
                throw new RuntimeException('Shopify (BioSteel) refused the product read: HTTP '.($result['status'] ?? '?').($message !== '' ? ', '.$message : '').'. The token needs read_products.');
            }

            $page = $result['data']['products'];
            foreach ($page['nodes'] as $product) {
                foreach ($product['variants']['nodes'] ?? [] as $variant) {
                    $out[] = $this->row($product, $variant);
                }
            }
            $after = ($page['pageInfo']['hasNextPage'] ?? false) ? $page['pageInfo']['endCursor'] : null;
        } while ($after !== null);

        return $out;
    }

    /** @return array{listing: array<string, mixed>, regular_price: ?float, promo_price: ?float} */
    private function row(array $product, array $variant): array
    {
        $variantId = self::numericId((string) $variant['id']);
        $price = self::money($variant['price'] ?? null);
        $compareAt = self::money($variant['compareAtPrice'] ?? null);
        $onSale = $price !== null && $compareAt !== null && $compareAt > $price;
        $variantTitle = trim((string) ($variant['title'] ?? ''));
        $url = $product['onlineStoreUrl'] ?? null;

        return [
            'listing' => [
                'retailer' => self::RETAILER,
                'channel' => 'online',
                'provider' => self::KEY,
                'retailer_product_id' => $variantId,
                'url' => $url ? $url.'?variant='.$variantId : null,
                'title' => mb_substr(trim($product['title'].($variantTitle !== '' && $variantTitle !== 'Default Title' ? ' – '.$variantTitle : '')), 0, 255),
                'sku' => self::blankToNull($variant['sku'] ?? null),
                'gtin' => self::blankToNull($variant['barcode'] ?? null),
            ],
            'regular_price' => $onSale ? $compareAt : $price,
            'promo_price' => $onSale ? $price : null,
        ];
    }

    /** Money comes as a decimal string ("24.99"); older versions sent an object with amount. */
    private static function money(mixed $value): ?float
    {
        if (is_array($value)) {
            $value = $value['amount'] ?? null;
        }

        return $value === null || $value === '' ? null : round((float) $value, 2);
    }

    private static function numericId(string $gid): string
    {
        return (string) preg_replace('~^.*/~', '', $gid);
    }

    private static function blankToNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 80);
    }
}
