<?php

namespace App\Console\Commands;

use App\Promotions\PromotionPuller;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * promotions:pull (spec 12.2): Amazon's promotion and coupon performance
 * reports, for promotions that started in the last 60 days; --days=730 once
 * for the two years Amazon keeps. Prints counts only.
 */
class PromotionsPullCommand extends Command
{
    protected $signature = 'promotions:pull {--days=60 : Promotions that started this many days back (Amazon keeps two years)}';

    protected $description = 'Reads Amazon\'s promotion and coupon performance reports';

    public function handle(PromotionPuller $puller): int
    {
        $days = max(1, min(730, (int) $this->option('days')));
        $started = microtime(true);
        $results = $puller->pull(CarbonImmutable::now()->subDays($days), CarbonImmutable::now());

        $this->table(['Report', 'Status', 'Rows', 'Error'], collect($results)->map(fn ($r, $kind) => [$kind, $r['status'], $r['rows'], $r['error'] ?? ''])->values()->all());
        $this->line(sprintf('%.1f s, peak memory %d MB.', microtime(true) - $started, intdiv(memory_get_peak_usage(true), 1048576)));

        return collect($results)->contains(fn ($r) => $r['status'] === 'failed') ? self::FAILURE : self::SUCCESS;
    }
}
