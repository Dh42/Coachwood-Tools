<?php

namespace App\Console\Commands;

use App\Deductions\RemittancePuller;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * deductions:pull (spec 12.1): Amazon's payments and their lines from the
 * Finance Remittance API. Daily for the last 60 days; --days=365 once to
 * read the whole year the API keeps. Prints counts only, never amounts.
 */
class DeductionsPullCommand extends Command
{
    protected $signature = 'deductions:pull {--days=60 : Payments from this many days back (the API keeps a year)}';

    protected $description = 'Reads Amazon payments and their deductions from the Finance Remittance API';

    public function handle(RemittancePuller $puller): int
    {
        $days = max(1, min(366, (int) $this->option('days')));
        $started = microtime(true);
        $result = $puller->pull(CarbonImmutable::now()->subDays($days), CarbonImmutable::now());

        $this->line(sprintf('%d payment(s) read, %d fetched with %d line(s). Status %s. %.1f s, peak memory %d MB.',
            $result['headers'], $result['fetched'], $result['lines'], $result['status'], microtime(true) - $started, intdiv(memory_get_peak_usage(true), 1048576)));
        if ($result['error'] !== null) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
