<?php

namespace App\Amazon\Probe;

use App\Services\Amazon\SpApiClient;
use LogicException;

/**
 * The shared SP-API client, restricted to reads. Every GET is allowed. The
 * only POSTs allowed create a report or a Data Kiosk query, or search
 * Subscribe & Save metrics, which read data and change nothing on the
 * account. Used by the probe, the history grab and Phase 1 ingestion. Anything else (for example the
 * inherited patchListing()) throws before a request is sent.
 */
class ProbeClient extends SpApiClient
{
    private const ALLOWED_POST_PATHS = [
        '/reports/2021-06-30/reports',
        '/dataKiosk/2023-11-15/queries',
        // listOfferMetrics is a search: it reads Subscribe & Save metrics (Phase 1, weekly-subscriptions).
        '/replenishment/2022-11-07/offers/metrics/search',
    ];

    /**
     * @return array{status: int, body: ?array}
     */
    public function call(string $method, string $path, array $query = [], ?array $jsonBody = null, ?string $refreshToken = null): array
    {
        return $this->request($method, $path, $query, $jsonBody, $refreshToken);
    }

    /** No waiting here: the probe, the history grab, ingestion and the remittance pull handle a 429 themselves. */
    protected function rateLimitWaits(): array
    {
        return [];
    }

    protected function request(string $method, string $path, array $query = [], ?array $jsonBody = null, ?string $refreshToken = null): array
    {
        $method = strtoupper($method);
        $allowed = $method === 'GET' || ($method === 'POST' && in_array($path, self::ALLOWED_POST_PATHS, true));

        if (! $allowed) {
            throw new LogicException("This SP-API client is read-only; refused {$method} {$path}.");
        }

        return parent::request($method, $path, $query, $jsonBody, $refreshToken);
    }
}
