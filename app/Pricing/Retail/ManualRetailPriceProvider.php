<?php

namespace App\Pricing\Retail;

/**
 * Any retailer, entered by a person on the Retailers page or imported as a
 * CSV (spec 10.4). Each entry needs evidence: a URL or a screenshot.
 */
final class ManualRetailPriceProvider implements RetailPriceProvider
{
    public const KEY = 'manual';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Entered by hand';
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
