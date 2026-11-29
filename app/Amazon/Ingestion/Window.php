<?php

namespace App\Amazon\Ingestion;

use Carbon\CarbonImmutable;

/**
 * One request's date range, both ends inclusive (Y-m-d, UTC).
 */
final class Window
{
    public function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
    ) {}

    public static function of(string $start, string $end): self
    {
        return new self(CarbonImmutable::parse($start, 'UTC')->startOfDay(), CarbonImmutable::parse($end, 'UTC')->startOfDay());
    }

    public function from(): string
    {
        return $this->start->format('Y-m-d');
    }

    public function to(): string
    {
        return $this->end->format('Y-m-d');
    }

    /** @return list<array{0: string, 1: string}> each day */
    public function days(): array
    {
        $out = [];
        for ($d = $this->start; $d->lte($this->end); $d = $d->addDay()) {
            $out[] = [$d->format('Y-m-d'), $d->format('Y-m-d')];
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string}> each whole Sunday-to-Saturday week inside the window */
    public function weeks(): array
    {
        $out = [];
        $d = $this->start->isSunday() ? $this->start : $this->start->next(CarbonImmutable::SUNDAY);
        for (; $d->addDays(6)->lte($this->end); $d = $d->addWeek()) {
            $out[] = [$d->format('Y-m-d'), $d->addDays(6)->format('Y-m-d')];
        }

        return $out;
    }

    /**
     * Splits [start, end] into windows of at most $days days.
     *
     * @return list<self>
     */
    public static function chunks(CarbonImmutable $start, CarbonImmutable $end, int $days): array
    {
        $out = [];
        for ($s = $start->startOfDay(); $s->lte($end); $s = $s->addDays($days)) {
            $e = $s->addDays($days - 1);
            $out[] = new self($s, $e->gt($end) ? $end->startOfDay() : $e);
        }

        return $out;
    }

    /**
     * The last $weeks whole Sunday-to-Saturday weeks that end at least
     * $lagDays before $today (vendor reports lag about 3 days, A.1).
     */
    public static function lastWeeks(CarbonImmutable $today, int $weeks, int $lagDays = 3): self
    {
        $end = $today->startOfDay()->subDays($lagDays);
        while (! $end->isSaturday()) {
            $end = $end->subDay();
        }

        return new self($end->subDays(7 * $weeks - 1), $end);
    }
}
