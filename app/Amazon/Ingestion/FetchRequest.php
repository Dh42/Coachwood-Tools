<?php

namespace App\Amazon\Ingestion;

/**
 * What to ask Amazon for, without asking: the Source describes it and the
 * Fetcher sends it. Kinds: report (Reports API), data_kiosk (a GraphQL
 * query), purchase_orders (Vendor Orders), replenishment (listOfferMetrics).
 */
final class FetchRequest
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public readonly string $kind,
        public readonly array $payload,
    ) {}
}
