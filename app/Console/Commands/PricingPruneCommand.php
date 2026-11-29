<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The retention rule for Pricing Intelligence's append-only tables (build
 * spec section 4, rule 2; Phase 2 plan, step 2). It deletes price
 * observations older than pricing.observation_retention_days, offers older
 * than pricing.offer_retention_days, and the queue
 * rows of scans older than pricing.scan_queue_retention_days.
 *
 * Small batches with a pause between them, for the shared server: each
 * batch picks its IDs through the observed_at index and deletes by ID.
 */
class PricingPruneCommand extends Command
{
    protected $signature = 'pricing:prune
        {--batch=2000 : Rows per delete}
        {--max-batches=100 : Stop after this many deletes; the next run carries on}
        {--pause-ms=200 : Pause between deletes}';

    protected $description = 'Deletes price observations and scan queue rows past their retention, in small batches';

    public function handle(): int
    {
        $days = (int) config('pricing.observation_retention_days');
        if ($days < 30) {
            $this->error("Refusing to prune with a retention of {$days} days.");

            return self::FAILURE;
        }

        $observations = $this->prune(
            fn () => DB::table('price_observations')->where('observed_at', '<', now()->subDays($days)->format('Y-m-d H:i:s'))->orderBy('observed_at'),
            'price_observations',
        );

        $offerDays = max(30, (int) config('pricing.offer_retention_days'));
        $offers = $this->prune(
            fn () => DB::table('offer_observations')->where('observed_at', '<', now()->subDays($offerDays)->format('Y-m-d H:i:s'))->orderBy('observed_at'),
            'offer_observations',
        );

        $queueDays = max(1, (int) config('pricing.scan_queue_retention_days'));
        $queue = $this->prune(
            fn () => DB::table('scan_queue')->whereIn('scan_run_id', DB::table('scan_runs')->select('id')->where('run_date', '<', now()->subDays($queueDays)->toDateString())),
            'scan_queue',
        );

        $this->info("Deleted {$observations} price observation(s) older than {$days} days, {$offers} offer(s) older than {$offerDays} days and {$queue} queue row(s) of scans older than {$queueDays} days.");

        return self::SUCCESS;
    }

    /** @param  callable(): Builder  $old */
    private function prune(callable $old, string $table): int
    {
        $batch = max(1, (int) $this->option('batch'));
        $pauseMs = max(0, (int) $this->option('pause-ms'));
        $deleted = 0;

        for ($i = 0; $i < max(1, (int) $this->option('max-batches')); $i++) {
            $ids = $old()->limit($batch)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $deleted += DB::table($table)->whereIn('id', $ids)->delete();
            if ($pauseMs > 0) {
                usleep($pauseMs * 1000);
            }
        }

        return $deleted;
    }
}
