<?php

namespace App\Console\Commands;

use App\Deductions\RemittancePuller;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * deductions:pull (spec 12.1): Amazon's payments and their lines from the
 * Finance Remittance API. Daily for the last 60 days; --days=365 once to
 * read the whole year the API keeps. Prints dates and counts only, never
 * amounts: a line per payment as it goes, then a summary.
 *
 * One pull at a time: a second one (the 08:40 schedule during a long manual
 * pull) stops at once, since both would share Amazon's rate limit. A pull
 * left 'running' by a process that ended is marked stopped.
 */
class DeductionsPullCommand extends Command
{
    protected $signature = 'deductions:pull {--days=60 : Payments from this many days back (the API keeps a year)}';

    protected $description = 'Reads Amazon payments and their deductions from the Finance Remittance API';

    public const LOCK = 'deductions:pull';

    /** Long enough for a year's pull; released at once when the pull ends. */
    public const LOCK_SECONDS = 6 * 3600;

    public function handle(RemittancePuller $puller): int
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->warn('Another deductions:pull is running, so this one stops. It reads the same payments.');

            return self::SUCCESS;
        }

        try {
            if (($stopped = $puller->closeAbandoned()) > 0) {
                $this->line("{$stopped} earlier pull(s) that never finished marked stopped.");
            }
            $days = max(1, min(366, (int) $this->option('days')));
            $started = microtime(true);
            $result = $puller->pull(CarbonImmutable::now()->subDays($days), CarbonImmutable::now(), fn (string $line) => $this->line($line));
        } finally {
            $lock->release();
        }

        $this->line(sprintf('%d payment(s) read, %d fetched with %d line(s), %d not saved. Status %s. %.1f s, peak memory %d MB.',
            $result['headers'], $result['fetched'], $result['lines'], $result['skipped'], $result['status'], microtime(true) - $started, intdiv(memory_get_peak_usage(true), 1048576)));
        if ($result['error'] !== null) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
