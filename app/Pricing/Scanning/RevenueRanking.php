<?php

namespace App\Pricing\Scanning;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Which products earn the most on Amazon.ca, for tier A (spec 10.3; Phase 2
 * plan, step 8) and the daily offers check (step 5).
 *
 * Ordered revenue over the trailing days, from this app's own Phase 1 data:
 * daily facts, or Amazon's weekly report where there are no daily facts yet.
 * With neither (before the first pulls and import), it reads the old app's
 * amazon_vendor_sales through the read-only `legacy` connection. If that
 * can't be read either, it falls back to active products by ID and logs a
 * warning, so a scan never stops for want of a ranking.
 */
final class RevenueRanking
{
    /** @return list<int> product IDs, highest revenue first, active products only */
    public function top(int $limit, int $days = 90): array
    {
        $active = DB::table('products')->where('active', true)->pluck('id', 'asin');

        $since = now()->subDays($days)->toDateString();
        $revenue = DB::table('amazon_asin_daily_facts')->where('fact_date', '>=', $since)->whereNotNull('ordered_revenue')
            ->groupBy('asin')->selectRaw('asin, sum(ordered_revenue) as revenue')->orderByDesc('revenue')->pluck('revenue', 'asin');
        if ($revenue->isEmpty()) {
            $revenue = DB::table('amazon_sales_period_reports')->where('period_type', 'week')->where('period_start', '>=', $since)
                ->groupBy('asin')->selectRaw('asin, sum(ordered_revenue) as revenue')->orderByDesc('revenue')->pluck('revenue', 'asin');
        }
        if ($revenue->isNotEmpty()) {
            return $this->rank($revenue, $active, $limit);
        }

        try {
            $revenue = DB::connection('legacy')->table('amazon_vendor_sales')
                ->where('period_type', 'week')
                ->where('period_start', '>=', now()->subDays($days)->toDateString())
                ->groupBy('asin')
                ->selectRaw('asin, sum(ordered_revenue) as revenue')
                ->orderByDesc('revenue')
                ->pluck('revenue', 'asin');
        } catch (Throwable $e) {
            Log::warning('Pricing: the revenue ranking could not read the old app\'s sales, so tier A falls back to product order.', ['error' => $e->getMessage()]);
            $revenue = collect();
        }

        return $this->rank($revenue, $active, $limit);
    }

    /** @return list<int> */
    private function rank(Collection $revenue, Collection $active, int $limit): array
    {
        $ranked = $revenue->keys()->filter(fn ($asin) => isset($active[$asin]))->map(fn ($asin) => (int) $active[$asin]);
        $rest = $active->values()->map(fn ($id) => (int) $id)->sort()->reject(fn ($id) => $ranked->contains($id));

        return $ranked->concat($rest)->take($limit)->values()->all();
    }
}
