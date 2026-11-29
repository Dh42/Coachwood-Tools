<?php

namespace App\Amazon\Ingestion;

use App\Amazon\Probe\DataKioskQuery;
use App\Amazon\Probe\ProbeClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Sends ingestion requests to Amazon through the read-only client
 * (ProbeClient refuses every write). The only path from Phase 1 ingestion
 * to Amazon.
 *
 * Carried over from the old app (Appendix A):
 * - reports wait up to 2,700 s, polled every 30 s
 * - Reports API documents say whether they're gzipped; Data Kiosk documents
 *   are always gzipped
 * - Data Kiosk rejects unknown fields in one validation pass, so the query is
 *   sent once more without them
 * - Replenishment: 20 ASINs a call, about one call a second
 * A 429 waits and tries again a bounded number of times (the existing
 * backoff rule). Anything else that fails returns `failed`, never an empty
 * document.
 */
class AmazonFetcher implements Fetcher
{
    public const MAX_WAIT_SECONDS = 2700;

    public const POLL_SECONDS = 30;

    public const RATE_LIMIT_PAUSE_SECONDS = 65;

    public const ATTEMPTS = 4;

    public function __construct(private readonly ProbeClient $client) {}

    public function fetch(FetchRequest $request): FetchResult
    {
        try {
            return match ($request->kind) {
                'report' => $this->report($request->payload),
                'data_kiosk' => $this->dataKiosk($request->payload['query']),
                'purchase_orders' => $this->purchaseOrders($request->payload),
                'replenishment' => $this->replenishment($request->payload),
            };
        } catch (Throwable $e) {
            return FetchResult::failed('exception', self::clip(class_basename($e).': '.$e->getMessage()), sent: $request->payload);
        }
    }

    /** @param  array{reportType: string, body: array<string, mixed>}  $payload */
    private function report(array $payload): FetchResult
    {
        $body = $payload['body'] + ['reportType' => $payload['reportType'], 'marketplaceIds' => [self::marketplace()]];
        $create = $this->withRetry(fn () => $this->client->call('POST', '/reports/2021-06-30/reports', [], $body));
        $reportId = $create['body']['reportId'] ?? null;
        if ($reportId === null) {
            return FetchResult::failed('http_'.$create['status'], self::errorText($create['body']) ?: 'Amazon did not accept the report request.', sent: $body);
        }

        $final = $this->poll('/reports/2021-06-30/reports/'.$reportId);
        if ($final === null) {
            return FetchResult::failed('timeout', 'Not finished after '.intdiv(self::MAX_WAIT_SECONDS, 60).' minutes.', $reportId, $body);
        }

        $status = $final['processingStatus'] ?? null;
        $documentId = $final['reportDocumentId'] ?? null;
        if ($status === 'CANCELLED') {
            return FetchResult::empty($reportId, 'Amazon cancelled the report: no data for this range.', $body);
        }
        if ($status === 'FATAL') {
            $detail = $documentId ? $this->reportDocument($documentId) : null;

            return FetchResult::failed('fatal', self::clip($detail ?: 'Report ended FATAL.'), $reportId, $body);
        }
        if ($documentId === null) {
            return FetchResult::empty($reportId, sent: $body);
        }

        return FetchResult::ok($this->reportDocument($documentId), $reportId, $documentId, $body);
    }

    private function reportDocument(string $documentId): string
    {
        $meta = $this->withRetry(fn () => $this->client->call('GET', '/reports/2021-06-30/documents/'.$documentId));
        $url = $meta['body']['url'] ?? null;
        if ($url === null) {
            throw new \RuntimeException('The report document had no download URL (HTTP '.$meta['status'].').');
        }
        $response = Http::timeout(300)->get($url);
        if (! $response->successful()) {
            throw new \RuntimeException('The report download failed with HTTP '.$response->status().'.');
        }
        $content = $response->body();

        return ($meta['body']['compressionAlgorithm'] ?? null) === 'GZIP' ? (string) gzdecode($content) : $content;
    }

    private function dataKiosk(DataKioskQuery $query): FetchResult
    {
        $sent = ['query' => $query->toGraphQl()];
        $response = $this->withRetry(fn () => $this->client->call('POST', '/dataKiosk/2023-11-15/queries', [], ['query' => $query->toGraphQl()]));

        if ($response['status'] === 400) {
            $rejected = DataKioskQuery::undefinedFields(self::errorText($response['body']));
            if ($rejected !== [] && ! $query->without($rejected)->isEmpty()) {
                $query = $query->without($rejected);
                $sent = ['query' => $query->toGraphQl(), 'fields_rejected' => $rejected];
                $response = $this->withRetry(fn () => $this->client->call('POST', '/dataKiosk/2023-11-15/queries', [], ['query' => $query->toGraphQl()]));
            }
        }

        $queryId = $response['body']['queryId'] ?? null;
        if ($queryId === null) {
            return FetchResult::failed('http_'.$response['status'], self::clip(self::errorText($response['body']) ?: 'Amazon did not accept the query.'), sent: $sent);
        }

        $final = $this->poll('/dataKiosk/2023-11-15/queries/'.$queryId);
        if ($final === null) {
            return FetchResult::failed('timeout', 'Not finished after '.intdiv(self::MAX_WAIT_SECONDS, 60).' minutes.', $queryId, $sent);
        }

        $status = $final['processingStatus'] ?? null;
        if ($status === 'CANCELLED') {
            return FetchResult::empty($queryId, 'Amazon cancelled the query: no data for this range.', $sent);
        }
        if ($status === 'FATAL') {
            $errorDocumentId = $final['errorDocumentId'] ?? null;
            $detail = $errorDocumentId ? $this->kioskDocument($errorDocumentId) : '';
            $decoded = json_decode($detail, true);
            $message = is_array($decoded) ? self::errorText(array_is_list($decoded) ? ['errors' => $decoded] : $decoded) : $detail;

            return FetchResult::failed('fatal', self::clip($message ?: 'Query ended FATAL.'), $queryId, $sent);
        }
        $documentId = $final['dataDocumentId'] ?? null;
        if ($documentId === null) {
            return FetchResult::empty($queryId, sent: $sent);
        }

        return FetchResult::ok($this->kioskDocument($documentId), $queryId, $documentId, $sent);
    }

    private function kioskDocument(string $documentId): string
    {
        $meta = $this->withRetry(fn () => $this->client->call('GET', '/dataKiosk/2023-11-15/documents/'.$documentId));
        $url = $meta['body']['documentUrl'] ?? null;
        if ($url === null) {
            throw new \RuntimeException('The Data Kiosk document had no download URL (HTTP '.$meta['status'].').');
        }
        $response = Http::timeout(300)->get($url);
        if (! $response->successful()) {
            throw new \RuntimeException('The Data Kiosk download failed with HTTP '.$response->status().'.');
        }
        $decoded = @gzdecode($response->body());

        return $decoded !== false ? $decoded : $response->body();
    }

    /**
     * Every page of every state asked for, as one JSON document:
     * {"orders": [{...order, "_state": "New"}, ...]}. Any failed page fails
     * the whole pull, so a snapshot is never published half-read.
     *
     * @param  array{createdAfter: string, createdBefore: string, states: list<string>}  $payload
     */
    private function purchaseOrders(array $payload): FetchResult
    {
        $orders = [];
        foreach ($payload['states'] as $state) {
            $nextToken = null;
            do {
                $query = array_filter([
                    'createdAfter' => $payload['createdAfter'], 'createdBefore' => $payload['createdBefore'],
                    'purchaseOrderState' => $state, 'limit' => 100, 'nextToken' => $nextToken,
                ]);
                $result = $this->withRetry(fn () => $this->client->call('GET', '/vendor/orders/v1/purchaseOrders', $query));
                if ($result['status'] !== 200) {
                    return FetchResult::failed('http_'.$result['status'], self::clip(self::errorText($result['body']) ?: "Purchase orders ({$state}) failed."), sent: $payload);
                }
                foreach ($result['body']['payload']['orders'] ?? [] as $order) {
                    $orders[] = $order + ['_state' => $state];
                }
                $nextToken = $result['body']['payload']['pagination']['nextToken'] ?? null;
            } while ($nextToken !== null);
        }

        return FetchResult::ok(json_encode(['orders' => $orders], JSON_UNESCAPED_SLASHES), sent: $payload);
    }

    /**
     * @param  array{asins: list<string>, dates: list<string>}  $payload  one call per date and 20 ASINs
     */
    private function replenishment(array $payload): FetchResult
    {
        $offers = [];
        $first = true;
        foreach ($payload['dates'] as $date) {
            foreach (array_chunk($payload['asins'], 20) as $asins) {
                if (! $first) {
                    Sleep::for(1100)->milliseconds();
                }
                $first = false;
                $body = [
                    'pagination' => ['limit' => 20, 'offset' => 0],
                    'filters' => [
                        'timeInterval' => ['startDate' => $date, 'endDate' => $date],
                        'timePeriodType' => 'PERFORMANCE',
                        'programTypes' => ['SUBSCRIBE_AND_SAVE'],
                        'aggregationFrequency' => 'WEEK',
                        'marketplaceId' => self::marketplace(),
                        'asins' => $asins,
                    ],
                ];
                $result = $this->withRetry(fn () => $this->client->call('POST', '/replenishment/2022-11-07/offers/metrics/search', [], $body));
                if ($result['status'] !== 200) {
                    return FetchResult::failed('http_'.$result['status'], self::clip(self::errorText($result['body']) ?: 'Subscribe & Save metrics failed.'), sent: ['dates' => $payload['dates'], 'asin_count' => count($payload['asins'])]);
                }
                array_push($offers, ...($result['body']['offers'] ?? []));
            }
        }

        return FetchResult::ok(json_encode(['offers' => $offers], JSON_UNESCAPED_SLASHES), sent: ['dates' => $payload['dates'], 'asin_count' => count($payload['asins'])]);
    }

    /** @return ?array the final status body, or null on timeout */
    private function poll(string $path): ?array
    {
        for ($elapsed = 0; $elapsed < self::MAX_WAIT_SECONDS;) {
            Sleep::for(self::POLL_SECONDS)->seconds();
            $elapsed += self::POLL_SECONDS;

            $response = $this->client->call('GET', $path);
            if ($response['status'] === 429 || $response['status'] >= 500) {
                continue;
            }
            if ($response['status'] !== 200) {
                throw new \RuntimeException('The status check failed with HTTP '.$response['status'].'.');
            }
            $status = $response['body']['processingStatus'] ?? null;
            if (! in_array($status, ['IN_QUEUE', 'IN_PROGRESS'], true)) {
                return $response['body'];
            }
        }

        return null;
    }

    /** @param  callable(): array{status: int, body: ?array}  $call */
    private function withRetry(callable $call): array
    {
        for ($attempt = 1; ; $attempt++) {
            $response = $call();
            if ($response['status'] !== 429 || $attempt >= self::ATTEMPTS) {
                return $response;
            }
            Sleep::for(self::RATE_LIMIT_PAUSE_SECONDS)->seconds();
        }
    }

    private static function marketplace(): string
    {
        return config('services.sp_api.vendor_marketplace_id') ?: 'A2EUQ1WTGCTBG2';
    }

    private static function errorText(?array $body): string
    {
        $parts = [];
        foreach ($body['errors'] ?? [] as $error) {
            $parts[] = trim(($error['code'] ?? '').' '.($error['message'] ?? '').' '.($error['details'] ?? ''));
        }

        return implode(' | ', array_filter($parts));
    }

    /** Removes ASINs and long IDs from Amazon's messages and caps their length. */
    public static function clip(string $message): string
    {
        $message = preg_replace('/\bB0[0-9A-Z]{8}\b/', '[asin]', $message);
        $message = preg_replace('/\b\d{9,}\b/', '[id]', $message);
        $message = trim(preg_replace('/\s+/', ' ', $message));

        return mb_strlen($message) > 480 ? mb_substr($message, 0, 480).'…' : $message;
    }
}
