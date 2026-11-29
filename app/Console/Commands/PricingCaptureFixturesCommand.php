<?php

namespace App\Console\Commands;

use App\Amazon\Probe\ProbeClient;
use App\Pricing\Fixtures\FixtureCleaner;
use App\Services\PriceMonitor\AmazonScraperProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * One-off, read-only (Phase 2 plan, step 1; approved 2026-11-29). Lesley runs
 * it on the server. It fetches up to 15 Amazon.ca product pages once, with
 * the old scanner's own code and a guest location cookie, and the SP-API
 * offers for the same ASINs with the seller token. It saves each raw, and a
 * cleaned copy (FixtureCleaner) that becomes a test fixture once a person
 * has read it.
 *
 * The old app scans Amazon.ca from the same IP address every two hours, so
 * this stays small: one pass, the old wave size and pause, no retries.
 * The output names no prices, only what each page was.
 */
class PricingCaptureFixturesCommand extends Command
{
    public const DIR = 'pricing/fixtures';

    public const MAX_ASINS = 15;

    private const AMAZON_CA = 'A2EUQ1WTGCTBG2';

    /** The old app's provinces seed: each capital's postal code. */
    private const POSTAL_CODES = ['ON' => 'M5H2N2', 'BC' => 'V8W1P6', 'AB' => 'T5J2R7', 'QC' => 'G1R2L3'];

    /**
     * What --pick looks for in the old app's latest complete run (Ontario
     * rows), and how many of each, so the pages cover every case the parser
     * has to tell apart. A deal badge, coupon or Subscribe & Save price can't
     * be picked in advance; the summary says which pages turned out to have one.
     */
    private const PICKS = [
        'amazon' => 2,
        'discounted' => 2,
        'belowcost' => 1,
        'third_party' => 3,
        'no_buy_box' => 2,
        'unavailable' => 2,
    ];

    /** The old scanner's stand-in seller values, which aren't sellers. */
    private const NOT_SELLERS = ['Amazon.ca', 'Unavailable', 'No buy box', 'Fetch failed', 'Bot check', 'Unknown'];

    protected $signature = 'pricing:capture-fixtures
        {--asin=* : The ASINs to fetch (up to 15)}
        {--pick : Choose the ASINs from the old app\'s latest complete scan, one set per kind of page}
        {--province=ON : The guest location to fetch as}
        {--offers-only : Fetch only the SP-API offers again, for --asin or the pages already saved; no Amazon.ca pages}
        {--force : Skip the confirmation}';

    protected $description = 'One-off, read-only: save up to 15 Amazon.ca product pages and their SP-API offers as test fixtures';

    public function handle(): int
    {
        $province = strtoupper((string) $this->option('province'));
        if (! isset(self::POSTAL_CODES[$province])) {
            $this->error('Unknown province "'.$province.'". One of: '.implode(', ', array_keys(self::POSTAL_CODES)).'.');

            return self::INVALID;
        }

        $kinds = [];
        $asins = array_values(array_unique(array_filter(array_map('trim', (array) $this->option('asin')))));
        if ($this->option('offers-only')) {
            return $this->offersOnly($asins);
        }
        if ($this->option('pick')) {
            $kinds = $this->pick();
            $asins = array_values(array_unique([...$asins, ...array_keys($kinds)]));
        }
        if ($asins === []) {
            $this->error('Give --asin (repeatable) or --pick.');

            return self::INVALID;
        }
        if (count($asins) > self::MAX_ASINS) {
            $this->error(count($asins).' ASINs given; the limit is '.self::MAX_ASINS.'.');

            return self::INVALID;
        }

        $sellerToken = config('services.sp_api.seller_refresh_token');
        $this->line(sprintf('Fetches %d Amazon.ca product pages once, as a guest in %s, and the SP-API offers for each%s.',
            count($asins), $province, filled($sellerToken) ? '' : ' (skipped: SP_API_SELLER_REFRESH_TOKEN is empty)'));
        if (! $this->option('force') && ! $this->confirm('Continue?', true)) {
            return self::FAILURE;
        }

        $disk = Storage::disk('local');
        $provider = $this->laravel->make(AmazonScraperProvider::class);

        try {
            $cookie = $provider->cookieForPostalCode(self::POSTAL_CODES[$province]);
        } catch (RuntimeException $e) {
            $this->error('The guest location cookie failed after 3 attempts, so nothing was fetched. Try again later.');

            return self::FAILURE;
        }

        $manifest = ['captured_at' => now()->toIso8601String(), 'province' => $province, 'pages' => []];
        $pages = $provider->fetchHtml($asins, $cookie);
        foreach ($asins as $asin) {
            $html = $pages[$asin] ?? null;
            $entry = ['picked_as' => $kinds[$asin] ?? 'given', 'page' => $html === null ? 'fetch_failed' : 'saved'];
            if ($html !== null) {
                $disk->put(self::DIR."/raw/{$asin}.html", $html);
                $disk->put(self::DIR."/clean/{$asin}.html", FixtureCleaner::clean($html));
                $entry += $this->describe($provider->parse($html), $html);
            }
            $manifest['pages'][$asin] = $entry;
        }

        if (filled($sellerToken)) {
            $client = $this->laravel->make(ProbeClient::class);
            foreach ($asins as $i => $asin) {
                if ($i > 0) {
                    Sleep::for(2100)->milliseconds(); // getItemOffers: 0.5 requests a second [D]
                }
                $manifest['pages'][$asin] += $this->offers($client, $asin, $sellerToken, $disk);
            }
        }

        $disk->put(self::DIR.'/manifest.json', FixtureCleaner::json($manifest));
        $this->summarise($manifest);

        return self::SUCCESS;
    }

    /**
     * Only the offers, again: for when the pages were saved but the offers
     * call was refused (it was, on 2026-11-29, until the seller account was
     * authorized again). No Amazon.ca page is fetched.
     *
     * @param  list<string>  $asins  empty means every page in the manifest
     */
    private function offersOnly(array $asins): int
    {
        $disk = Storage::disk('local');
        $manifest = $disk->exists(self::DIR.'/manifest.json')
            ? json_decode($disk->get(self::DIR.'/manifest.json'), true)
            : ['captured_at' => now()->toIso8601String(), 'province' => null, 'pages' => []];
        $asins = $asins !== [] ? $asins : array_keys($manifest['pages']);
        $sellerToken = config('services.sp_api.seller_refresh_token');

        if ($asins === []) {
            $this->error('No saved pages to fetch offers for. Give --asin.');

            return self::INVALID;
        }
        if (count($asins) > self::MAX_ASINS) {
            $this->error(count($asins).' ASINs given; the limit is '.self::MAX_ASINS.'.');

            return self::INVALID;
        }
        if (blank($sellerToken)) {
            $this->error('SP_API_SELLER_REFRESH_TOKEN is empty.');

            return self::FAILURE;
        }

        $this->line(sprintf('Fetches the SP-API offers for %d ASINs. No Amazon.ca pages.', count($asins)));
        if (! $this->option('force') && ! $this->confirm('Continue?', true)) {
            return self::FAILURE;
        }

        $client = $this->laravel->make(ProbeClient::class);
        foreach ($asins as $i => $asin) {
            if ($i > 0) {
                Sleep::for(2100)->milliseconds(); // getItemOffers: 0.5 requests a second [D]
            }
            $manifest['pages'][$asin] = array_merge($manifest['pages'][$asin] ?? ['picked_as' => 'given', 'page' => 'not fetched'],
                $this->offers($client, $asin, $sellerToken, $disk));
        }

        $disk->put(self::DIR.'/manifest.json', FixtureCleaner::json($manifest));
        $this->summarise($manifest);

        return self::SUCCESS;
    }

    private function summarise(array $manifest): void
    {
        $disk = Storage::disk('local');
        $this->table(['ASIN', 'Picked as', 'Page', 'Seller', 'Price', 'List', 'Delivery', 'Deal/coupon/S&S text', 'Offers'],
            array_map(fn (string $asin, array $e) => [
                $asin, $e['picked_as'], $e['page'], $e['seller'] ?? '', $e['has_price'] ?? '', $e['has_list_price'] ?? '',
                $e['has_delivery'] ?? '', implode(', ', $e['mentions'] ?? []), $e['offers'] ?? '',
            ], array_keys($manifest['pages']), $manifest['pages']));

        $this->line('Saved in '.$disk->path(self::DIR).'. The raw/ pages stay on the server.');
        $this->line('Send the clean/ folder and manifest.json, for example:');
        $this->line('  tar -czf ~/pricing-fixtures.tar.gz -C '.$disk->path(self::DIR).' clean manifest.json');
    }

    /**
     * @return array<string, string> ASIN => the kind of page it was picked as
     */
    private function pick(): array
    {
        $legacy = DB::connection('legacy');
        $run = $legacy->table('scan_runs')->where('status', 'complete')->orderByDesc('run_date')->orderByDesc('id')->first();
        if ($run === null) {
            return [];
        }

        $rows = $legacy->table('price_checks')
            ->join('products', 'products.id', '=', 'price_checks.product_id')
            ->where('price_checks.scan_run_id', $run->id)
            ->where('price_checks.province_code', 'ON')
            ->orderBy('products.asin')
            ->get(['products.asin', 'price_checks.status', 'price_checks.seller']);

        $picked = [];
        foreach (self::PICKS as $kind => $count) {
            foreach ($rows as $row) {
                if ($count === 0) {
                    break;
                }
                if (! isset($picked[$row->asin]) && $this->kindOf($row) === $kind) {
                    $picked[$row->asin] = $kind;
                    $count--;
                }
            }
        }

        return $picked;
    }

    private function kindOf(object $row): ?string
    {
        return match (true) {
            $row->seller === 'Unavailable' => 'unavailable',
            $row->seller === 'No buy box' => 'no_buy_box',
            $row->seller === 'Amazon.ca' && $row->status === 'discounted' => 'discounted',
            $row->seller === 'Amazon.ca' && $row->status === 'belowcost' => 'belowcost',
            $row->seller === 'Amazon.ca' && $row->status === 'ok' => 'amazon',
            $row->seller !== null && ! in_array($row->seller, self::NOT_SELLERS, true) => 'third_party',
            default => null,
        };
    }

    /**
     * What the page turned out to be, without its prices or the seller's name.
     *
     * @param  array{price: ?float, pageList: ?float, source: string, blocked: bool, deliveryText: ?string}  $parsed
     */
    private function describe(array $parsed, string $html): array
    {
        $seller = match (true) {
            $parsed['blocked'] => 'bot check',
            in_array($parsed['source'], self::NOT_SELLERS, true) => $parsed['source'],
            default => 'third party',
        };
        $mentions = array_keys(array_filter([
            'deal' => (bool) preg_match('/dealBadge|Limited time deal|Lightning Deal/i', $html),
            'coupon' => (bool) preg_match('/couponBadge|promoPriceBlockMessage|Apply \$?[0-9.,]+ coupon/i', $html),
            'subscribe & save' => (bool) preg_match('/snsAccordion|Subscribe &amp; Save|Subscribe & Save/i', $html),
        ]));

        return [
            'seller' => $seller,
            'has_price' => $parsed['price'] !== null ? 'yes' : 'no',
            'has_list_price' => $parsed['pageList'] !== null ? 'yes' : 'no',
            'has_delivery' => $parsed['deliveryText'] !== null ? 'yes' : 'no',
            'mentions' => $mentions,
        ];
    }

    private function offers(ProbeClient $client, string $asin, string $sellerToken, Filesystem $disk): array
    {
        try {
            $response = $client->call('GET', '/products/pricing/v0/items/'.rawurlencode($asin).'/offers',
                ['MarketplaceId' => self::AMAZON_CA, 'ItemCondition' => 'New'], null, $sellerToken);
        } catch (Throwable $e) {
            return ['offers' => 'failed: '.class_basename($e)];
        }

        $body = $response['body'] ?? [];
        $disk->put(self::DIR."/clean/{$asin}.offers.json", FixtureCleaner::json(['status' => $response['status'], 'body' => $body]));
        $count = count($body['payload']['Offers'] ?? []);

        return ['offers' => $response['status'] === 200 ? "{$count} offers" : 'HTTP '.$response['status']];
    }
}
