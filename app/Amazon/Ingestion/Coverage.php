<?php

namespace App\Amazon\Ingestion;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The completeness gate that forecasts and alerts check (spec 6.1, step 9).
 *
 * A period's effective status is its latest coverage row, except that a
 * later failed pull doesn't undo data an earlier pull published: Amazon
 * not answering today leaves yesterday's published values standing.
 */
final class Coverage
{
    /** Statuses a forecast or alert may use. `partial` is usable and shown as a warning. */
    public const USABLE = ['complete', 'provisional', 'partial'];

    /**
     * Each period's effective coverage for one family in a range.
     *
     * @return Collection<string, object> period_start => coverage row
     */
    public static function effective(string $family, string $from, string $to): Collection
    {
        return DB::table('amazon_ingestion_coverage')
            ->where('metric_family', $family)->whereBetween('period_start', [$from, $to])
            ->orderBy('id')->get()
            ->groupBy(fn ($row) => substr((string) $row->period_start, 0, 10))
            ->map(function (Collection $rows) {
                $latest = $rows->last();
                if ($latest->status === 'missing') {
                    return $rows->whereNotNull('published_at')->last() ?? $latest;
                }

                return $latest;
            });
    }

    /**
     * The periods in [from, to] that a forecast must not use: missing,
     * quarantined or never pulled.
     *
     * @param  'DAY'|'WEEK'  $grain
     * @return array<string, string> period_start => status
     */
    public static function blocking(string $family, string $grain, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $window = new Window($from->startOfDay(), $to->startOfDay());
        $periods = $grain === Source::DAY ? $window->days() : $window->weeks();
        $effective = self::effective($family, $window->from(), $window->to());

        $blocking = [];
        foreach ($periods as [$start]) {
            $status = $effective[$start]->status ?? 'never_pulled';
            if (! in_array($status, self::USABLE, true)) {
                $blocking[$start] = $status;
            }
        }

        return $blocking;
    }

    public static function isAvailable(string $family, string $grain, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return self::blocking($family, $grain, $from, $to) === [];
    }
}
