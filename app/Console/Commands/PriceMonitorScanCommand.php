<?php

namespace App\Console\Commands;

use App\Models\PriceObservation;
use App\Models\Product;
use App\Models\Province;
use App\Models\ProvinceCookie;
use App\Models\ScanQueueItem;
use App\Models\ScanRun;
use App\Services\PriceMonitor\AmazonScraperProvider;
use App\Services\PriceMonitor\CheckEvaluator;
use App\Services\PriceMonitor\DemoProvider;
use App\Services\PriceMonitor\PriceProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Direct port of the legacy standalone tool's scan.php cron entry point.
 *
 *   - If today's scan is already complete, it does nothing and exits.
 *   - If today's scan hasn't started, it builds the day's queue
 *     (every active product x every province) and starts working through it.
 *   - If a previous invocation stopped partway (self-imposed time budget, or
 *     a suspected ban), this invocation resumes from whatever is still
 *     'pending' in scan_queue — it does not re-scrape anything already done.
 *
 * Deliberately no flock()-style lock file here (unlike the legacy script) —
 * the platform's Scheduler already wraps every registered task in
 * ->withoutOverlapping(), the same overlap guarantee provided one layer up.
 *
 * Phase 2 (docs/phase-2-plan.md, step 3): ported, writing price_observations
 * instead of price_checks, with the parser's own status and new fields as
 * well as the old evaluation. Its task stays off until the `pricing` group
 * moves at the end of Phase 3 (decision 2026-11-29): only one app may scan
 * Amazon.ca, and that is the old app until then. Runs here are
 * source = new_app, so a run copied from the old app for the same day is
 * never picked up or resumed by mistake.
 */
class PriceMonitorScanCommand extends Command
{
    protected $signature = 'price-monitor:scan';

    protected $description = 'Scrapes Amazon.ca prices/delivery estimates for the active product catalog across every tracked province';

    public function handle(): int
    {
        $startedAt = time();
        $today = today()->toDateString();

        $run = $this->existingRun($today);

        if ($run && $run->status === 'complete') {
            $this->info("Run for {$today} is already complete ({$run->done_items}/{$run->total_items} items). Nothing to do.");

            return self::SUCCESS;
        }

        if (! $run) {
            $productIds = $this->productIds();
            $provinceCodes = $this->provinceCodes();

            if ($productIds->isEmpty() || $provinceCodes->isEmpty()) {
                $this->warn('No active products or no provinces configured — nothing to scan.');

                return self::FAILURE;
            }

            $totalItems = $productIds->count() * $provinceCodes->count();

            $run = DB::transaction(function () use ($today, $totalItems, $productIds, $provinceCodes) {
                $run = ScanRun::create([
                    'run_date' => $today,
                    'source' => 'new_app',
                    'tier' => $this->tier(),
                    'status' => 'in_progress',
                    'total_items' => $totalItems,
                    'started_at' => now(),
                    'last_ran_at' => now(),
                ]);

                $rows = [];
                foreach ($productIds as $productId) {
                    foreach ($provinceCodes as $code) {
                        $rows[] = [
                            'scan_run_id' => $run->id,
                            'product_id' => $productId,
                            'province_code' => $code,
                            'status' => 'pending',
                            'attempts' => 0,
                            'updated_at' => now(),
                        ];
                    }
                }
                foreach (array_chunk($rows, 500) as $chunk) {
                    ScanQueueItem::insert($chunk);
                }

                return $run;
            });

            $this->info("Created run #{$run->id} for {$today} with {$totalItems} (product x province) items.");
        } else {
            $run->update(['status' => 'in_progress', 'last_ran_at' => now()]);
            $this->info("Resuming run #{$run->id} for {$today} ({$run->done_items}/{$run->total_items} done so far, was '{$run->status}').");
        }

        $productsByAsin = [];
        if (config('price_monitor.provider') === 'demo') {
            foreach (Product::all() as $p) {
                $productsByAsin[$p->asin] = [
                    'list_price' => $p->list_price !== null ? (float) $p->list_price : null,
                    'cost' => $p->cost !== null ? (float) $p->cost : null,
                ];
            }
        }
        $provider = $this->makeProvider($productsByAsin);

        $consecutiveBlocked = 0;
        $stopReason = null;
        $doneThisRun = 0;
        $budget = $this->pageBudget();
        $queuedProvinces = ScanQueueItem::where('scan_run_id', $run->id)->distinct()->pluck('province_code')->all();

        foreach (Province::whereIn('code', $queuedProvinces)->get() as $province) {
            $cookie = $this->getProvinceCookie($provider, $province);

            while (true) {
                if (time() - $startedAt > config('price_monitor.max_runtime_seconds')) {
                    $stopReason = 'time budget reached';
                    break 2;
                }
                if ($budget !== null && $doneThisRun >= $budget) {
                    $stopReason = 'daily page ceiling reached';
                    break 2;
                }

                $batch = ScanQueueItem::query()
                    ->where('scan_run_id', $run->id)
                    ->where('province_code', $province->code)
                    ->where('status', 'pending')
                    ->orderBy('id')
                    ->limit($budget === null ? config('price_monitor.scrape_concurrency') : min(config('price_monitor.scrape_concurrency'), $budget - $doneThisRun))
                    ->with('product')
                    ->get();

                if ($batch->isEmpty()) {
                    break; // this province is done, move to the next
                }

                $asins = $batch->pluck('product.asin')->all();
                $live = $provider->fetch($asins, $cookie);

                foreach ($batch as $item) {
                    $page = $live[$item->product->asin] ?? null;
                    $result = CheckEvaluator::evaluate(
                        [
                            'list_price' => $item->product->list_price !== null ? (float) $item->product->list_price : null,
                            'cost' => $item->product->cost !== null ? (float) $item->product->cost : null,
                        ],
                        $page,
                        config('price_monitor.discount_threshold')
                    );

                    PriceObservation::create(self::observation($run, $item->product_id, $province->code, $page, $result));

                    $item->update(['status' => 'done']);
                    $doneThisRun++;

                    $consecutiveBlocked = $result['blocked'] ? $consecutiveBlocked + 1 : 0;
                }

                $run->update([
                    'done_items' => $run->done_items + $batch->count(),
                    'consecutive_blocks' => $consecutiveBlocked,
                    'last_ran_at' => now(),
                ]);

                if ($consecutiveBlocked >= config('price_monitor.bot_check_streak_limit')) {
                    $stopReason = "suspected ban ({$consecutiveBlocked} consecutive blocked pages)";
                    break 2;
                }

                if (config('price_monitor.scrape_delay_ms') > 0) {
                    usleep(config('price_monitor.scrape_delay_ms') * 1000);
                }
            }
        }

        $remaining = ScanQueueItem::where('scan_run_id', $run->id)->where('status', 'pending')->count();

        if ($remaining === 0) {
            $run->update(['status' => 'complete', 'completed_at' => now(), 'note' => null]);
            $this->info("Run #{$run->id} complete. Scraped {$doneThisRun} items this invocation.");
            $this->afterComplete($run);
        } else {
            $status = ($stopReason !== null && str_starts_with($stopReason, 'suspected ban')) ? 'throttled' : 'in_progress';
            $run->update(['status' => $status, 'note' => $stopReason ?? 'queue not yet drained']);
            $this->info("Run #{$run->id} paused ({$status}): ".($stopReason ?? 'queue not yet drained')
                .". Scraped {$doneThisRun} items this invocation, {$remaining} remain — next cron tick will resume.");

            return $this->whenThrottled($status);
        }

        return self::SUCCESS;
    }

    /*
     * Hooks for pricing:scan's tiers (PricingScanCommand, Phase 2 step 8).
     * The defaults are the old app's once-a-day scan, unchanged.
     */

    /** The tier this command scans: null for the old daily scan. */
    protected function tier(): ?string
    {
        return null;
    }

    /** The run to carry on with, or a complete one meaning "nothing to do"; null starts a new run. */
    protected function existingRun(string $today): ?ScanRun
    {
        return ScanRun::where('source', 'new_app')->whereNull('tier')->where('run_date', $today)->first();
    }

    /** @return Collection<int, int> */
    protected function productIds(): Collection
    {
        return Product::active()->pluck('id');
    }

    /** @return Collection<int, string> */
    protected function provinceCodes(): Collection
    {
        return Province::pluck('code');
    }

    /** Pages this invocation may still load; null for no limit. */
    protected function pageBudget(): ?int
    {
        return null;
    }

    protected function afterComplete(ScanRun $run): void {}

    /** The old command exits as success when throttled (Appendix B); pricing:scan fails, so the scheduler emails. */
    protected function whenThrottled(string $status): int
    {
        return self::SUCCESS;
    }

    /**
     * The old evaluation plus what the page showed. A provider that gives no
     * status of its own (the demo one) gets one from its old-style result.
     *
     * @param  ?array<string, mixed>  $page  the provider's result for this ASIN
     * @param  array<string, mixed>  $result  CheckEvaluator::evaluate()
     * @return array<string, mixed>
     */
    public static function observation(ScanRun $run, int $productId, string $province, ?array $page, array $result): array
    {
        $status = $page['status'] ?? match (true) {
            $page === null => 'fetch_failed',
            (bool) $result['blocked'] => 'blocked',
            $result['price'] !== null => 'ok',
            default => 'no_offer',
        };

        return [
            'scan_run_id' => $run->id,
            'product_id' => $productId,
            'province_code' => $province,
            'observed_at' => now(),
            'source' => 'new_app',
            'status' => $status,
            'evaluation' => $result['status'],
            'price' => $result['price'],
            'page_list_price' => $result['page_list_price'],
            'seller' => $result['seller'],
            'delivery_text' => $result['delivery_text'],
            'delivery_days' => $result['delivery_days'],
            'discount_pct' => $result['discount_pct'],
            'over_cost_pct' => $result['over_cost_pct'],
            'sns_price' => $page['snsPrice'] ?? null,
            'availability_text' => $page['availabilityText'] ?? null,
            'deal_badge' => $page['dealBadge'] ?? null,
            'promo_text' => $page['promoText'] ?? null,
            'coupon_text' => $page['couponText'] ?? null,
        ];
    }

    private function makeProvider(array $productsByAsin): PriceProvider
    {
        return match (config('price_monitor.provider')) {
            'demo' => new DemoProvider($productsByAsin),
            default => new AmazonScraperProvider(
                config('price_monitor.scrape_concurrency'),
                config('price_monitor.scrape_delay_ms'),
                config('price_monitor.scrape_timeout'),
            ),
        };
    }

    /**
     * Durable replacement for the legacy $_SESSION-based cookie cache — a CLI
     * cron process has no browser session to keep one in.
     */
    private function getProvinceCookie(PriceProvider $provider, Province $province): string
    {
        if (! $provider instanceof AmazonScraperProvider) {
            return ''; // the demo provider ignores cookies entirely
        }

        $cached = ProvinceCookie::find($province->code);

        if ($cached && now()->diffInHours($cached->fetched_at) < config('price_monitor.cookie_max_age_hours')) {
            return $cached->cookie_header;
        }

        $this->info("Fetching a fresh guest-location cookie for {$province->code} ({$province->postal})...");

        try {
            $cookie = $provider->cookieForPostalCode($province->postal);
        } catch (RuntimeException $e) {
            // cookieForPostalCode() already retried 3x internally — this is a
            // real failure, not a blip. Caching a bad "no location confirmed"
            // cookie here silently wipes out an entire province's entire day
            // (every product read as regionally unavailable), since it then
            // gets reused for every check that day. Falling back to whatever
            // cookie is already on file (even past its normal refresh age) is
            // far safer than that — a slightly stale but VALID location beats
            // a fresh but broken one.
            $this->warn("  WARNING: {$province->code} cookie refresh failed ({$e->getMessage()}) — ".
                ($cached ? 'falling back to the existing cookie on file.' : 'no prior cookie to fall back to.'));

            return $cached->cookie_header ?? '';
        }

        ProvinceCookie::updateOrCreate(
            ['province_code' => $province->code],
            ['cookie_header' => $cookie, 'fetched_at' => now()]
        );

        return $cookie;
    }
}
