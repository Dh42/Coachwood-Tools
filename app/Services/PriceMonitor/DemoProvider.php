<?php

namespace App\Services\PriceMonitor;

use DateTime;

/**
 * Deterministic fake prices for exercising the scan/dashboard without
 * hitting Amazon. Needs each ASIN's list/cost price as an "anchor" to fake
 * a plausible price around.
 */
final class DemoProvider implements PriceProvider
{
    /** @param  array<string, array{list_price: ?float, cost: ?float}>  $productsByAsin */
    public function __construct(private readonly array $productsByAsin = []) {}

    public function fetch(array $asins, string $cookie = ''): array
    {
        $out = [];
        foreach ($asins as $asin) {
            $row = $this->productsByAsin[$asin] ?? null;
            $anchor = $row['list_price'] ?? $row['cost'] ?? null;
            if ($anchor === null) {
                $out[$asin] = ['price' => null, 'pageList' => null, 'source' => 'No buy box', 'blocked' => false, 'deliveryText' => null];

                continue;
            }

            $seed = crc32($asin) % 1000 / 1000;
            $shift = 1.02 - ($seed * 0.55);

            $deliveryDays = (int) round($seed * 6);
            $deliveryDate = (new DateTime)->modify("+$deliveryDays days");
            $deliveryText = match (true) {
                $deliveryDays === 0 => 'Today',
                $deliveryDays === 1 => 'Tomorrow, '.$deliveryDate->format('F j'),
                default => $deliveryDate->format('l, F j'),
            };

            $out[$asin] = [
                'price' => round($anchor * $shift, 2),
                'pageList' => $row['list_price'] ?? null,
                'source' => $seed > 0.75 ? 'Third party' : 'Amazon.ca',
                'blocked' => false,
                'deliveryText' => $deliveryText,
            ];
        }

        return $out;
    }
}
