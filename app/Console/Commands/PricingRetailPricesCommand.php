<?php

namespace App\Console\Commands;

use App\Pricing\Retail\Crawl\PageFetcher;
use App\Pricing\Retail\Crawl\RetailerBlocked;
use App\Pricing\Retail\MatchSuggester;
use App\Pricing\Retail\RetailPriceProvider;
use App\Pricing\Retail\RetailPriceStore;
use App\Pricing\Retail\ShopifyRetailPriceProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads the automated retailer price sources (Phase 2 step 6; spec 10.4):
 * our own Shopify stores (BioSteel and Canadian Protein), read-only, and the
 * retailer sites in pricing.crawl.retailers (decision 2026-12-10). A store
 * whose token isn't set is skipped with a line saying so. A site that
 * refuses the crawler is reported as blocked and left alone. Each listing's price is
 * stored as a price state; listings the source no longer returns are marked
 * inactive. Then it suggests matches from SKUs and barcodes for a person to
 * review. A source that fails makes the command fail, so the scheduler
 * emails admins; the others still run.
 */
class PricingRetailPricesCommand extends Command
{
    protected $signature = 'pricing:retail-prices {--only= : Read one source, by its key (shopify_bs, shopify_cp, wellca, costco_ca)}';

    protected $description = 'Reads the automated retailer price sources (our Shopify stores and retailer sites) and suggests product matches';

    public function handle(RetailPriceStore $store, MatchSuggester $suggester): int
    {
        $failed = false;
        $only = $this->option('only');
        $providers = array_filter($this->providers(), fn (RetailPriceProvider $p) => $only === null || $p->key() === $only);
        if ($providers === []) {
            $this->error("No retailer price source has the key \"{$only}\".");

            return self::FAILURE;
        }

        foreach ($providers as $provider) {
            if ($provider instanceof ShopifyRetailPriceProvider && ! $provider->configured()) {
                $this->line($provider->label().': skipped, its store and token are not set.');

                continue;
            }

            try {
                $rows = $provider->collect();
            } catch (RetailerBlocked $e) {
                $this->error($provider->label().': blocked. '.$e->getMessage().' Nothing was read or changed; its prices stay as they were.');
                $failed = true;

                continue;
            } catch (Throwable $e) {
                $this->error($provider->label().': '.$e->getMessage());
                $failed = true;

                continue;
            }

            $now = now();
            $counts = ['new' => 0, 'same' => 0];
            $before = DB::table('retailer_listings')->where('provider', $provider->key())->count();
            $seen = [];
            DB::transaction(function () use ($rows, $store, $provider, $now, &$counts, &$seen) {
                foreach ($rows as $row) {
                    $id = $store->listing($row['listing'] + ['active' => true]);
                    $seen[] = $id;
                    $counts[$store->recordState($id, $row['regular_price'], $row['promo_price'], $provider->key(), $provider->evidenceType(), $now)]++;
                }
                // Only after a complete read: a source that returned nothing is
                // more likely broken than empty, so nothing is retired then.
                if ($seen !== []) {
                    DB::table('retailer_listings')->where('provider', $provider->key())->where('active', true)->whereNotIn('id', $seen)
                        ->update(['active' => false, 'updated_at' => now()]);
                }
            });

            $added = DB::table('retailer_listings')->where('provider', $provider->key())->count() - $before;
            $this->info(sprintf('%s: %d listing(s), %d new price(s), %d unchanged.%s', $provider->label(), count($rows), $counts['new'], $counts['same'],
                $added > 0 && $before > 0 ? " {$added} new listing(s) to match." : ''));
        }

        $this->info(sprintf('Suggested %d new match(es) for review.', $suggester->run()));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<RetailPriceProvider> */
    private function providers(): array
    {
        // One fetcher for every crawler, so the page ceiling covers the whole run.
        $pages = new PageFetcher;

        return [
            ...array_map(fn (string $brand) => new ShopifyRetailPriceProvider(brand: $brand), array_keys(ShopifyRetailPriceProvider::STORES)),
            ...array_map(fn (string $class) => new $class($pages), (array) config('pricing.crawl.retailers')),
        ];
    }
}
