<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\Source;
use App\Amazon\Ingestion\Window;
use App\Amazon\Probe\DataKioskQuery;

/**
 * A Data Kiosk vendor analytics query, grouped by ASIN. The document is
 * JSONL: one line per period, each with `metrics: [{groupByKey: {asin},
 * metrics: {...}}]` (A.1: streamed line by line). Amounts are asked for in
 * CAD (A.1: without it they come back in USD).
 */
abstract class DataKioskSource extends Source
{
    /** @return array<int|string, mixed> the metrics selection */
    abstract protected function metrics(): array;

    /**
     * One ASIN's values from its metrics block. Only keys the document has
     * are returned, so a narrower query (the history grab) leaves other
     * columns alone.
     *
     * @param  array<string, mixed>  $m
     * @return array{values: array<string, mixed>, currency: ?string}
     */
    abstract protected function values(array $m): array;

    protected function currencyCode(): ?string
    {
        return 'CAD';
    }

    public function system(): string
    {
        return 'data_kiosk';
    }

    public function query(Window $window): DataKioskQuery
    {
        return new DataKioskQuery('manufacturingView', $this->grain(), $window->from(), $window->to(), ['asin'], $this->metrics(), $this->currencyCode());
    }

    public function request(Window $window): FetchRequest
    {
        return new FetchRequest('data_kiosk', ['query' => $this->query($window)]);
    }

    public function parse(string $content): array
    {
        $rows = [];
        foreach (preg_split('/\r?\n/', $content) as $line) {
            $period = json_decode(trim($line), true);
            if (! is_array($period) || ! is_array($period['metrics'] ?? null)) {
                continue;
            }
            foreach ($period['metrics'] as $entry) {
                $read = $this->values($entry['metrics'] ?? []);
                $rows[] = [
                    'asin' => $entry['groupByKey']['asin'] ?? null,
                    'period_start' => self::date($period['startDate'] ?? null),
                    'period_end' => self::date($period['endDate'] ?? null),
                    'currency' => $read['currency'],
                    'values' => $read['values'],
                ];
            }
        }

        return $rows;
    }

    /** @param  array<string, mixed>  $node */
    protected static function amount(array $node, string ...$path): ?float
    {
        foreach ($path as $key) {
            if (! is_array($node) || ! array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
        }

        return self::num($node);
    }

    /** True when the metrics block has this path (even if its value is null). */
    protected static function has(array $node, string ...$path): bool
    {
        foreach ($path as $key) {
            if (! is_array($node) || ! array_key_exists($key, $node)) {
                return false;
            }
            $node = $node[$key];
        }

        return true;
    }
}
