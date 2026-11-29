<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ScanRun;
use App\Pricing\Alerts\Recipients;
use App\Pricing\Scanning\RevenueRanking;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The tiered Amazon.ca scan (spec 10.3; Phase 2 plan, step 8), on the ported
 * scanner (PriceMonitorScanCommand):
 * - tier A: the top products by revenue (pricing.tier_a_size), Ontario only,
 *   a new run every 4 hours; the task runs hourly so a cut-short run resumes
 * - tier B: every active product in every province, once a day
 *
 * Both share one daily page ceiling (pricing.daily_page_ceiling) and keep the
 * 25-minute cap, the resume-from-queue behaviour and the stop after 5 bot
 * checks in a row. Unlike the old scan, a throttled run fails, so the
 * scheduler emails admins (Appendix B). A finished run with too many
 * unreadable or offerless pages is marked suspect and admins are emailed
 * (spec 10.1, parser health).
 *
 * Off until the pricing group moves at the end of Phase 3 (decision
 * 2026-11-29): only one app may scan Amazon.ca.
 */
class PricingScanCommand extends PriceMonitorScanCommand
{
    public const TIER_A_HOURS = 4;

    protected $signature = 'pricing:scan
        {--tier=B : A (top products, Ontario, every 4 hours) or B (every active product and province, daily)}';

    protected $description = 'Tiered Amazon.ca price scan under a daily page ceiling (Pricing Intelligence)';

    protected function tier(): ?string
    {
        return strtoupper((string) $this->option('tier')) === 'A' ? 'A' : 'B';
    }

    protected function existingRun(string $today): ?ScanRun
    {
        if ($this->tier() === 'B') {
            return ScanRun::where('source', 'new_app')->where('tier', 'B')->where('run_date', $today)->first();
        }

        $last = ScanRun::where('source', 'new_app')->where('tier', 'A')->orderByDesc('id')->first();
        if ($last === null) {
            return null;
        }
        // A finished tier A run is "nothing to do" until 4 hours after it started.
        if ($last->status === 'complete') {
            return $last->started_at !== null && $last->started_at->gt(now()->subHours(self::TIER_A_HOURS)) ? $last : null;
        }

        return $last;
    }

    protected function productIds(): Collection
    {
        if ($this->tier() === 'B') {
            return Product::active()->pluck('id');
        }

        return collect(app(RevenueRanking::class)->top((int) config('pricing.tier_a_size'), (int) config('pricing.revenue_ranking_days')));
    }

    protected function provinceCodes(): Collection
    {
        return $this->tier() === 'A' ? collect([config('pricing.tier_a_province')]) : parent::provinceCodes();
    }

    /** What's left of today's page ceiling, shared by both tiers. */
    protected function pageBudget(): ?int
    {
        $used = DB::table('price_observations')->where('source', 'new_app')
            ->where('observed_at', '>=', today()->format('Y-m-d H:i:s'))->count();

        return max(0, (int) config('pricing.daily_page_ceiling') - $used);
    }

    protected function whenThrottled(string $status): int
    {
        return $status === 'throttled' ? self::FAILURE : self::SUCCESS;
    }

    /** Parser health (spec 10.1): a markup change must not read as mass unavailability. */
    protected function afterComplete(ScanRun $run): void
    {
        $counts = DB::table('price_observations')->where('scan_run_id', $run->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $total = (int) $counts->sum();
        $bad = (int) ($counts['parse_failed'] ?? 0) + (int) ($counts['no_offer'] ?? 0);
        $limit = (float) config('pricing.parser_health_max_pct');

        if ($total < 20 || $bad / $total * 100 <= $limit) {
            return;
        }

        $note = sprintf('suspect: %d of %d pages unreadable or without an offer (over %s%%)', $bad, $total, $limit);
        $run->update(['note' => $note]);
        $this->warn("Run #{$run->id} {$note}.");

        try {
            $to = Recipients::emails();
            if ($to !== []) {
                Mail::raw("Pricing Intelligence: scan run #{$run->id} (tier {$run->tier}, {$run->run_date->toDateString()}) is {$note}. Amazon may have changed its page layout. Check a few products on the dashboard before trusting this scan.", fn ($m) => $m->to($to)->subject('Amazon.ca scan looks wrong: check the parser'));
            }
        } catch (Throwable $e) {
            Log::error('Pricing: the parser health email could not be sent', ['message' => $e->getMessage()]);
        }
    }
}
