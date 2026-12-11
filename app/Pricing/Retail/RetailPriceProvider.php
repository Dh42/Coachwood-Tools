<?php

namespace App\Pricing\Retail;

/**
 * One retailer price source (spec 10.4). Every source writes to
 * retailer_price_observations through RetailPriceStore, under its key.
 *
 * An automated source returns each listing with its current prices from
 * collect(); a source people keep (Costco, manual entries) returns nothing
 * there, and its prices arrive through the Retailers page.
 */
interface RetailPriceProvider
{
    /** The provider column: costco, shopify_bs, shopify_cp, wellca, costco_ca, manual. */
    public function key(): string;

    public function label(): string;

    /** The evidence type its observations carry: api, feed, page (read from the retailer's site), manual or import. */
    public function evidenceType(): string;

    /**
     * @return list<array{listing: array<string, mixed>, regular_price: ?float, promo_price: ?float}>
     */
    public function collect(): array;
}
