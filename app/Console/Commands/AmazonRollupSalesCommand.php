<?php

namespace App\Console\Commands;

use App\Amazon\Rollups\SalesRollups;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Rebuilds `amazon_sales_rollups` from the daily facts (SalesRollups).
 * Daily it rebuilds the last 10 weeks and the last two calendar months,
 * which covers Amazon's restatements; --all rebuilds all history. Counts only.
 */
class AmazonRollupSalesCommand extends Command
{
    protected $signature = 'amazon:rollup-sales
        {--all : Rebuild every week and month, not just the recent ones}';

    protected $description = 'Roll the daily Amazon sales facts up into weekly and monthly totals per ASIN (Amazon Sales Trends)';

    public function handle(SalesRollups $rollups): int
    {
        $today = CarbonImmutable::today();
        $from = $this->option('all') ? null : $today->subWeeks(10)->min($today->subMonthNoOverflow()->startOfMonth());

        $report = $rollups->build($from);

        $this->info(sprintf('Built %d week(s) and %d month(s), %d row(s). %d period(s) skipped: a day in them is missing, quarantined or not pulled yet.',
            $report['weeks'], $report['months'], $report['rows'], $report['skipped']));

        return self::SUCCESS;
    }
}
