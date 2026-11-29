<?php

namespace App\Pricing\Scanning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Which products earn the most on Amazon.ca, for tier A (spec 10.3; Phase 2
 * plan, step 8) and the daily offers check (step 5).
 *
 * Until Phase 1 builds this app's own sales facts, it reads the old app's
 * weekly sales (amazon_vendor_sales, ordered revenue) over the trailing days
 * through the read-only `legacy` connection. Phase 1 replaces the query.
 * If the old database can't be read, it falls back to active products by ID
 * and logs a warning, so a scan never stops for want of a ranking.
 */
final class RevenueRanking
{
    /** @return list<int> product IDs, highest revenue first, active products only */
    public function top(int $limit, int $days = 90): array
    {
        $active = DB::table('products')->where('active', true)->pluck('id', 'asin');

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

        $ranked = $revenue->keys()->filter(fn ($asin) => isset($active[$asin]))->map(fn ($asin) => (int) $active[$asin]);
        $rest = $active->values()->map(fn ($id) => (int) $id)->sort()->reject(fn ($id) => $ranked->contains($id));

        return $ranked->concat($rest)->take($limit)->values()->all();
    }
}
