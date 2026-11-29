<?php

namespace App\Console\Commands;

use App\Pricing\Offers\OfferCollector;
use App\Pricing\Scanning\RevenueRanking;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Other sellers on BioSteel's Amazon.ca listings (spec 10.2/10.3; Phase 2
 * plan, step 5): tier A (the top products by revenue) daily, every active
 * product twice a week. Read-only, through the offers API: it loads no
 * Amazon.ca page, so it is outside the one-scraper rule and runs now.
 */
class PricingOffersScanCommand extends Command
{
    protected $signature = 'pricing:offers-scan
        {--tier=A : A (the top products by revenue) or all (every active product)}';

    protected $description = 'Collects the offers (seller IDs, prices, buy box) on BioSteel\'s Amazon.ca listings from SP-API';

    public function handle(OfferCollector $collector, RevenueRanking $ranking): int
    {
        if (blank(config('services.sp_api.seller_refresh_token'))) {
            $this->error('SP_API_SELLER_REFRESH_TOKEN is empty.');

            return self::FAILURE;
        }

        $tier = strtolower((string) $this->option('tier')) === 'all' ? 'all' : 'A';
        $ids = $tier === 'all'
            ? DB::table('products')->where('active', true)->orderBy('id')->pluck('id')->all()
            : $ranking->top((int) config('pricing.tier_a_size'), (int) config('pricing.revenue_ranking_days'));

        $products = DB::table('products')->whereIn('id', $ids)->get(['id', 'asin'])->sortBy(fn ($p) => array_search($p->id, $ids, true));
        $report = $collector->collect($products);

        $this->info(sprintf('Tier %s: %d listing(s) read, %d offer(s) stored, %d failed.', $tier, $report['listings'], $report['offers'], $report['failed']));
        foreach ($report['failures'] as $reason => $asins) {
            $this->warn(sprintf('  %d failed with %s: %s', count($asins), $reason, implode(', ', $asins)));
        }

        return $report['failed'] > 0 && $report['listings'] === 0 ? self::FAILURE : self::SUCCESS;
    }
}
