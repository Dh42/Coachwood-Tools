<?php

namespace App\Forecast\Engine;

/**
 * Everything the demand models read, loaded once (HistoryLoader) so the
 * backtest can refit at every origin without going back to the database.
 * Weeks run Sunday to Saturday and are numbered from the first full week.
 */
final class History
{
    /** @var list<string> week starts (Sundays), Y-m-d */
    public array $weeks = [];

    /** @var array<int, bool> week index => every day's sales usable in the ledger */
    public array $complete = [];

    /** @var array<string, array<int, int|null>> ASIN => week index => ordered units (null when the week isn't complete) */
    public array $units = [];

    /** @var array<string, list<int>> ASIN => running total of daily ordered units, by day from the first week (usable days only) */
    public array $dailyPrefix = [];

    /** @var list<int> running count of usable days */
    public array $usablePrefix = [];

    /** @var array<string, array<int, array{0: float, 1: string}>> ASIN => week index => [availability 0-1, source] */
    public array $availability = [];

    /** @var array<string, int|null> ASIN => family (product_groups id) */
    public array $family = [];

    /** @var array<int, string> family id => name */
    public array $familyNames = [];

    /** @var array<string, array<int, list<array{id: int, type: string, depth: ?float, multiplier: ?float, confirmed: bool, planned: bool}>>> ASIN => week index (may be past the last week) => events */
    public array $events = [];

    /** @var array<string, float> ASIN => ordered revenue over the last 52 complete weeks */
    public array $revenue = [];

    /** @var array<string, int> ASIN => first week with a sale */
    public array $firstSaleWeek = [];

    /** @var list<string> active products' ASINs */
    public array $asins = [];

    /** @var array{pairs: int, mean_abs_diff: ?float, correlation: ?float} the price monitor's availability against Amazon's out-of-stock rate, weeks with both */
    public array $availabilityCheck = ['pairs' => 0, 'mean_abs_diff' => null, 'correlation' => null];

    /** @var array<int, int> week index => month 1-12 (of its Wednesday) */
    private array $monthCache = [];

    public function __construct(public readonly int $firstDayNum = 0) {}

    public function lastWeek(): int
    {
        return count($this->weeks) - 1;
    }

    public function weekStart(int $i): string
    {
        return gmdate('Y-m-d', ($this->firstDayNum + 7 * $i) * 86400);
    }

    public function weekEnd(int $i): string
    {
        return gmdate('Y-m-d', ($this->firstDayNum + 7 * $i + 6) * 86400);
    }

    public function weekOf(string $date): int
    {
        return (int) floor((self::dayNum($date) - $this->firstDayNum) / 7);
    }

    public function month(int $i): int
    {
        return $this->monthCache[$i] ??= (int) gmdate('n', ($this->firstDayNum + 7 * $i + 3) * 86400);
    }

    /** Ordered units and usable days in the $days days ending on the Saturday of week $i. @return array{0: int, 1: int} */
    public function trailingDays(string $asin, int $i, int $days): array
    {
        $end = 7 * $i + 7;
        $start = max(0, $end - $days);
        $prefix = $this->dailyPrefix[$asin] ?? null;
        $units = $prefix === null ? 0 : $prefix[$end] - $prefix[$start];

        return [$units, $this->usablePrefix[$end] - $this->usablePrefix[$start]];
    }

    public static function dayNum(string $date): int
    {
        return intdiv((int) strtotime(substr($date, 0, 10).' 00:00:00 UTC'), 86400);
    }
}
