<?php

namespace App\Console\Commands;

use App\Amazon\Ingestion\IngestionPipeline;
use App\Amazon\Ingestion\Source;
use App\Amazon\Ingestion\SourceRegistry;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Pulls one source from Amazon through the ingestion pipeline (Phase 1
 * plan, section 2). Reads only. Without --from/--to it pulls the source's
 * usual trailing window.
 *
 * Fails (so the scheduler emails admins) when a request fails or a period
 * is quarantined. A single day Amazon leaves out of a document is reported
 * but doesn't fail the run: daily inventory does that (A.1).
 */
class AmazonIngestCommand extends Command
{
    protected $signature = 'amazon:ingest
        {source : One of the source keys, e.g. vendor-sales-daily}
        {--from= : First day (Y-m-d) instead of the usual window}
        {--to= : Last day (Y-m-d), default the usual window\'s end}';

    protected $description = 'Pulls one Amazon data source into the fact tables, through the ingestion ledger (read-only)';

    public function handle(IngestionPipeline $pipeline): int
    {
        $source = SourceRegistry::get((string) $this->argument('source'));
        $windows = $this->windows($source);
        if ($windows === []) {
            $this->warn('Nothing to pull: this source has no scheduled window. Give --from and --to.');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($windows as $window) {
            $this->line(sprintf('%s %s to %s ...', $source->key(), $window->from(), $window->to()));
            $result = $pipeline->run($source, $window);
            $tally = array_count_values($result['periods']);
            ksort($tally);
            $this->line(sprintf('  request #%d %s, %d row(s); periods: %s', $result['request_id'], $result['status'], $result['rows'],
                $tally === [] ? 'none' : implode(', ', array_map(fn ($status, $n) => "{$n} {$status}", array_keys($tally), $tally))));
            if ($result['error']) {
                $this->warn('  '.$result['error']);
            }
            $failed = $failed || in_array($result['status'], ['failed', 'empty'], true) || isset($tally['quarantined']);
        }

        if ($failed) {
            $this->error('Something needs a look: see Data Reliability.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<Window> */
    private function windows(Source $source): array
    {
        $today = CarbonImmutable::today('UTC');
        if (! $this->option('from') && ! $this->option('to')) {
            return $source->windows($today);
        }
        if ($source->grain() === Source::SNAPSHOT) {
            $this->warn('This source is a snapshot of today; --from and --to are ignored.');

            return $source->windows($today);
        }

        $default = $source->windows($today)[0] ?? new Window($today->subDays(3), $today->subDays(3));
        $from = CarbonImmutable::parse($this->option('from') ?: $default->from(), 'UTC')->startOfDay();
        $to = CarbonImmutable::parse($this->option('to') ?: $default->to(), 'UTC')->startOfDay();
        if ($source->grain() === Source::WEEK) {
            $from = $from->isSunday() ? $from : $from->next(CarbonImmutable::SUNDAY);
            $to = $to->isSaturday() ? $to : $to->previous(CarbonImmutable::SATURDAY);
        }

        return $from->gt($to) ? [] : Window::chunks($from, $to, $source->maxWindowDays());
    }
}
