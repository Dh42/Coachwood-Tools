<?php

namespace App\Services\PriceMonitor;

interface PriceProvider
{
    /**
     * @param  string[]  $asins
     * @param  string  $cookie  Cookie header to send with each request. Empty string
     *                          falls back to whatever the provider considers default.
     * @return array<string, array{price: ?float, pageList: ?float, source: string, blocked: bool, deliveryText: ?string}>
     */
    public function fetch(array $asins, string $cookie = ''): array;
}
