<?php

namespace App\Console\Commands;

use App\Amazon\Backfill\HistoryGrabPlan;
use App\Amazon\Ingestion\Coverage;
use App\Amazon\Ingestion\IngestionPipeline;
use App\Amazon\Ingestion\Sources\DataKioskDaily;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

/**
 * Fills daily sales history from Data Kiosk, back to Amazon's two-year
 * limit (spec 9.2, Phase 1: deeper backfill). Only days with no usable
 * coverage are asked for, in runs of at most 31 days, one query at a time
 * (Data Kiosk allows few at once). Reads only. Safe to stop and run again.
 */
class AmazonBackfillDailyCommand extends Command
{
    protected $signature = 'amazon:backfill-daily
        {--from= : First day (Y-m-d); default the earliest day Amazon still allows}
        {--to= : Last day (Y-m-d); default 3 days ago}
        {--dry-run : List the windows it would ask for, and stop}';

    protected $description = 'Backfills daily Amazon sales from Data Kiosk for days not yet covered (read-only)';

    public function handle(IngestionPipeline $pipeline, DataKioskDaily $source): int
    {
        $now = CarbonImmutable::now('UTC');
        $earliest = CarbonImmutable::parse(HistoryGrabPlan::earliestAllowed($now), 'UTC');
        $from = CarbonImmutable::parse($this->option('from') ?: $earliest->format('Y-m-d'), 'UTC')->startOfDay();
        if ($from->lt($earliest)) {
            $this->warn("Amazon refuses days before {$earliest->format('Y-m-d')} (two-year limit); starting there.");
            $from = $earliest;
        }
        $to = CarbonImmutable::parse($this->option('to') ?: $now->subDays(3)->format('Y-m-d'), 'UTC')->startOfDay();

        $windows = self::gapWindows(array_keys(Coverage::blocking($source->family(), 'DAY', $from, $to)), DataKioskDaily::WINDOW_DAYS);
        $days = array_sum(array_map(fn (Window $w) => $w->start->diffInDays($w->end) + 1, $windows));
        $this->info(sprintf('%d day(s) without usable daily sales between %s and %s, in %d request(s).', $days, $from->format('Y-m-d'), $to->format('Y-m-d'), count($windows)));

        if ($this->option('dry-run')) {
            foreach ($windows as $w) {
                $this->line("  {$w->from()} to {$w->to()}");
            }

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($windows as $i => $window) {
            if ($i > 0) {
                Sleep::for(5)->seconds();
            }
            $result = $pipeline->run($source, $window);
            $tally = array_count_values($result['periods']);
            $this->line(sprintf('  %s to %s: %s, %d row(s), %d day(s) usable', $window->from(), $window->to(), $result['status'], $result['rows'],
                ($tally['complete'] ?? 0) + ($tally['provisional'] ?? 0) + ($tally['partial'] ?? 0)));
            if ($result['error']) {
                $this->warn('    '.$result['error']);
                $failed++;
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Consecutive days grouped into windows of at most $max days.
     *
     * @param  list<string>  $days  sorted Y-m-d
     * @return list<Window>
     */
    public static function gapWindows(array $days, int $max): array
    {
        sort($days);
        $windows = [];
        $start = $prev = null;
        foreach ($days as $day) {
            $d = CarbonImmutable::parse($day, 'UTC');
            if ($start !== null && $prev->addDay()->eq($d) && $start->diffInDays($d) < $max) {
                $prev = $d;

                continue;
            }
            if ($start !== null) {
                $windows[] = new Window($start, $prev);
            }
            $start = $prev = $d;
        }
        if ($start !== null) {
            $windows[] = new Window($start, $prev);
        }

        return $windows;
    }
}
