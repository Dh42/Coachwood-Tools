<?php

namespace Tests\Support;

use App\Amazon\Ingestion\Fetcher;
use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\FetchResult;

/**
 * Stands in for Amazon in ingestion tests: answers each request with the
 * next queued result and records what was asked for.
 */
final class FakeFetcher implements Fetcher
{
    /** @var list<FetchResult> */
    public array $queue = [];

    /** @var list<FetchRequest> */
    public array $requests = [];

    public function push(FetchResult ...$results): self
    {
        array_push($this->queue, ...$results);

        return $this;
    }

    public function fetch(FetchRequest $request): FetchResult
    {
        $this->requests[] = $request;

        return array_shift($this->queue) ?? FetchResult::failed('no_fake', 'The test queued no answer for this request.');
    }

    /** A Reports API sales document (salesByAsin). Every value is made up. */
    public static function sales(array $rows): string
    {
        return json_encode(['reportSpecification' => ['reportType' => 'GET_VENDOR_SALES_REPORT'], 'salesByAsin' => array_map(fn (array $r) => [
            'startDate' => $r['date'], 'endDate' => $r['end'] ?? $r['date'], 'asin' => $r['asin'],
            'orderedUnits' => $r['units'], 'orderedRevenue' => ['amount' => $r['revenue'] ?? $r['units'] * 10, 'currencyCode' => $r['currency'] ?? 'CAD'],
            'shippedUnits' => $r['shipped'] ?? $r['units'], 'shippedRevenue' => ['amount' => ($r['shipped'] ?? $r['units']) * 10, 'currencyCode' => $r['currency'] ?? 'CAD'],
            'shippedCogs' => ['amount' => ($r['shipped'] ?? $r['units']) * 6, 'currencyCode' => $r['currency'] ?? 'CAD'],
            'customerReturns' => $r['returns'] ?? 0,
        ], $rows)]);
    }
}
