<?php

namespace App\Console\Commands;

use App\Pricing\Retail\MatchSuggester;
use App\Pricing\Retail\RetailPriceProvider;
use App\Pricing\Retail\RetailPriceStore;
use App\Pricing\Retail\ShopifyRetailPriceProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads the automated retailer price sources (Phase 2 step 6; spec 10.4):
 * our own Shopify stores (BioSteel and Canadian Protein), read-only. A store
 * whose token isn't set is skipped with a line saying so. Each listing's price is
 * stored as a price state; listings the source no longer returns are marked
 * inactive. Then it suggests matches from SKUs and barcodes for a person to
 * review. A source that fails makes the command fail, so the scheduler
 * emails admins; the others still run.
 */
class PricingRetailPricesCommand extends Command
{
    protected $signature = 'pricing:retail-prices';

    protected $description = 'Reads the automated retailer price sources (our Shopify stores) and suggests product matches';

    public function handle(RetailPriceStore $store, MatchSuggester $suggester): int
    {
        $failed = false;
        foreach ($this->providers() as $provider) {
            if ($provider instanceof ShopifyRetailPriceProvider && ! $provider->configured()) {
                $this->line($provider->label().': skipped, its store and token are not set.');

                continue;
            }

            try {
                $rows = $provider->collect();
            } catch (Throwable $e) {
                $this->error($provider->label().': '.$e->getMessage());
                $failed = true;

                continue;
            }

            $now = now();
            $counts = ['new' => 0, 'same' => 0];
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

            $this->info(sprintf('%s: %d listing(s), %d new price(s), %d unchanged.', $provider->label(), count($rows), $counts['new'], $counts['same']));
        }

        $this->info(sprintf('Suggested %d new match(es) for review.', $suggester->run()));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<RetailPriceProvider> */
    private function providers(): array
    {
        return array_map(fn (string $brand) => new ShopifyRetailPriceProvider(brand: $brand), array_keys(ShopifyRetailPriceProvider::STORES));
    }
}
