<?php

namespace App\Amazon\Ingestion;

use Carbon\CarbonImmutable;

/**
 * One kind of Amazon pull (Phase 1 plan, section 2): what to ask for, how to
 * read the document, and where its rows go. A Source never talks to Amazon
 * itself: IngestionPipeline sends its FetchRequest through the Fetcher, so a
 * source can be tested on a saved document.
 */
abstract class Source
{
    public const DAY = 'DAY';

    public const WEEK = 'WEEK';

    /** One coverage period per pull: the day it was taken. */
    public const SNAPSHOT = 'SNAPSHOT';

    /** The command argument, e.g. vendor-sales-daily. */
    abstract public function key(): string;

    /** The metric family coverage is recorded under. Two sources may share one (Data Kiosk backfill and the daily report). */
    abstract public function family(): string;

    /** reports_api, data_kiosk, vendor_orders or replenishment */
    abstract public function system(): string;

    abstract public function grain(): string;

    public function reportType(): ?string
    {
        return null;
    }

    public function parserVersion(): string
    {
        return 'v1';
    }

    /** A probe capability whose `role_missing` result means this pull can't work. */
    public function capabilityKey(): ?string
    {
        return null;
    }

    /**
     * The windows a scheduled run pulls.
     *
     * @return list<Window>
     */
    abstract public function windows(CarbonImmutable $today): array;

    abstract public function request(Window $window): FetchRequest;

    /**
     * The document's rows. Rows without an ASIN are dropped and counted by the
     * pipeline; a value Amazon didn't send is left out of `values` (or null),
     * never zero.
     *
     * @return list<array{asin: ?string, period_start: ?string, period_end: ?string, currency: ?string, values: array<string, mixed>}>
     */
    abstract public function parse(string $content): array;

    /** The longest window one request may cover (`amazon:ingest --from/--to` splits longer ranges). */
    public function maxWindowDays(): int
    {
        return $this->grain() === self::WEEK ? 35 : 31;
    }

    /** The value whose period total is compared between pulls (quarantine), or null for none. */
    public function unitsField(): ?string
    {
        return null;
    }

    /**
     * Writes one period's rows. Runs inside the pipeline's transaction.
     *
     * @param  list<array{asin: string, period_start: string, period_end: string, currency: ?string, values: array<string, mixed>}>  $rows
     */
    abstract public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void;

    /**
     * The periods a window should cover.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function periods(Window $window): array
    {
        return match ($this->grain()) {
            self::DAY => $window->days(),
            self::WEEK => $window->weeks(),
            default => [[$window->to(), $window->to()]],
        };
    }

    protected static function marketplace(): string
    {
        return config('services.sp_api.vendor_marketplace_id') ?: 'A2EUQ1WTGCTBG2';
    }

    protected static function date(mixed $value): ?string
    {
        return is_string($value) && strlen($value) >= 10 ? substr($value, 0, 10) : null;
    }

    protected static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) round((float) $value) : null;
    }

    protected static function num(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** A fraction as a percentage, as the old tools store it (0.25 => 25). */
    protected static function pct(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value * 100, 4) : null;
    }
}
