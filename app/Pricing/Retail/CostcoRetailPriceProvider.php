<?php

namespace App\Pricing\Retail;

/**
 * Costco (spec 10.4): kept by hand on the Retailers page's Costco tab or as a
 * CSV, by an admin (Lesley maintains it, decision 2026-11-29). The warehouse
 * price and the Costco.ca price are two listings, so they're stored apart.
 * No value check (D3) and no matches: its three products are exclusive.
 */
final class CostcoRetailPriceProvider implements RetailPriceProvider
{
    public const KEY = 'costco';

    public const RETAILER = 'Costco';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Costco (kept by hand)';
    }

    public function evidenceType(): string
    {
        return 'manual';
    }

    public function collect(): array
    {
        return [];
    }
}
