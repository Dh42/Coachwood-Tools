<?php

namespace App\Pricing\Retail;

use App\Services\CombinedShipping\ShopifyGraphQlClient;
use InvalidArgumentException;
use RuntimeException;

/**
 * One of our own Shopify stores (spec 10.4): BioSteel's, and since
 * 2026-12-10 Canadian Protein's (the plan's "can be added later the same
 * way"). Read-only: every active product's variants with their price,
 * compare-at price, SKU and barcode, through the store's existing GraphQL
 * client and token (config/combined_shipping.php, brand BS or CP).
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

    /** brand => [provider key, retailer name]. The order is the order they are read in. */
    public const STORES = [
        'BS' => [self::KEY, self::RETAILER],
        'CP' => ['shopify_cp', 'Canadian Protein Shopify'],
    ];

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

    public function __construct(private readonly ?ShopifyGraphQlClient $client = null, private readonly string $brand = 'BS')
    {
        if (! isset(self::STORES[$brand])) {
            throw new InvalidArgumentException("No Shopify retailer price source for brand \"{$brand}\".");
        }
    }

    /** @return list<string> every store's provider key */
    public static function keys(): array
    {
        return array_column(self::STORES, 0);
    }

    /** Whether the brand's store and token are set. A store that isn't is skipped, not failed. */
    public function configured(): bool
    {
        return filled(config("combined_shipping.brands.{$this->brand}.store")) && filled(config("combined_shipping.brands.{$this->brand}.access_token"));
    }

    public function key(): string
    {
        return self::STORES[$this->brand][0];
    }

    public function label(): string
    {
        return self::STORES[$this->brand][1];
    }

    public function evidenceType(): string
    {
        return 'api';
    }

    public function collect(): array
    {
        $client = $this->client ?? new ShopifyGraphQlClient($this->brand);
        $client->ensureConfigured();
        $out = [];
        $after = null;

        do {
            $result = $client->query(self::QUERY, ['after' => $after]);
            if (! empty($result['errors']) || ($result['status'] ?? 200) >= 400 || ! isset($result['data']['products'])) {
                $message = collect($result['errors'] ?? [])->map(fn ($e) => is_array($e) ? ($e['message'] ?? json_encode($e)) : (string) $e)->implode('; ');
                throw new RuntimeException('Shopify refused the product read: HTTP '.($result['status'] ?? '?').($message !== '' ? ', '.$message : '').'. The token needs read_products.');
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
                'retailer' => $this->label(),
                'channel' => 'online',
                'provider' => $this->key(),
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
