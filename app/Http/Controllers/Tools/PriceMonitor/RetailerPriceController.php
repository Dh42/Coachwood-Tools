<?php

namespace App\Http\Controllers\Tools\PriceMonitor;

use App\Http\Controllers\Controller;
use App\Pricing\Retail\CostcoRetailPriceProvider;
use App\Pricing\Retail\ManualRetailPriceProvider;
use App\Pricing\Retail\RetailCsvParser;
use App\Pricing\Retail\RetailPriceStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pricing Intelligence: retailer prices and product matching (Phase 2 step 6;
 * spec 10.4, 10.5; docs/phase-2-step-6-plan.md).
 *
 * Tabs: every listing's latest price; the match review; the Costco table;
 * prices entered by hand. Anyone with the tool adds prices and reviews
 * matches, and each entry records who; only admins keep the Costco table
 * (Lesley maintains it, decision 2026-11-29) [A].
 */
class RetailerPriceController extends Controller
{
    public const TABS = ['prices', 'matches', 'costco', 'add'];

    public const CHANNELS = ['online' => 'Online', 'warehouse' => 'Warehouse', 'store' => 'In store'];

    public const PROVINCES = ['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'NT', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT'];

    public const EQUIVALENCE = ['exact' => 'Exact', 'equivalent_pack' => 'Equivalent pack', 'related' => 'Related'];

    public function index(Request $request): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'prices';
        $isAdmin = $request->user()->hasRole('admin');

        $data = match ($tab) {
            'prices' => $this->pricesTab($request),
            'matches' => $this->matchesTab(),
            'costco' => $this->costcoTab($request),
            'add' => $this->addTab(),
        };

        return view('tools.pricing-intelligence.retailers', $data + [
            'tab' => $tab,
            'isAdmin' => $isAdmin,
            'reviewCount' => DB::table('retailer_product_matches')->whereIn('match_status', ['probable', 'needs_review'])->count(),
            'lastPull' => DB::table('retailer_price_observations')->whereIn('evidence_type', ['api', 'page'])->max('last_seen_at'),
        ]);
    }

    public function storeEntry(Request $request, RetailPriceStore $store): RedirectResponse
    {
        $data = $request->validate([
            'listing_id' => ['nullable', 'integer', Rule::exists('retailer_listings', 'id')->where('provider', ManualRetailPriceProvider::KEY)],
            'retailer' => ['required_without:listing_id', 'nullable', 'string', 'max:60'],
            'channel' => ['required_without:listing_id', 'nullable', Rule::in(array_keys(self::CHANNELS))],
            'title' => ['required_without:listing_id', 'nullable', 'string', 'max:255'],
            'url' => ['nullable', 'url:http,https', 'max:500'],
            'units_per_pack' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'regular_price' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'promo_price' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'promo_start' => ['nullable', 'date'],
            'promo_end' => ['nullable', 'date', 'after_or_equal:promo_start'],
            'observed_on' => ['required', 'date', 'before_or_equal:today'],
            'region' => ['nullable', Rule::in(self::PROVINCES)],
            'evidence_url' => ['nullable', 'url:http,https', 'max:500'],
            'screenshot' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp,pdf'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        // Evidence (spec 10.4): a URL or a screenshot. The listing's own URL counts.
        $evidenceUrl = $data['evidence_url'] ?? $data['url'] ?? (isset($data['listing_id']) ? DB::table('retailer_listings')->where('id', $data['listing_id'])->value('url') : null);
        if ($evidenceUrl === null && ! $request->hasFile('screenshot')) {
            throw ValidationException::withMessages(['evidence_url' => __('Add the page\'s URL or a screenshot, as evidence of the price.')]);
        }

        $listingId = isset($data['listing_id']) ? (int) $data['listing_id'] : $store->listing([
            'retailer' => trim($data['retailer']), 'channel' => $data['channel'], 'provider' => ManualRetailPriceProvider::KEY,
            'title' => trim($data['title']), 'url' => $data['url'] ?? null, 'units_per_pack' => $data['units_per_pack'] ?? null,
        ]);
        $path = $request->hasFile('screenshot') ? $request->file('screenshot')->store('retailer-evidence', 'local') : null;

        $store->recordEntry($listingId, [
            'observed_at' => Carbon::parse($data['observed_on'])->isToday() ? now()->format('Y-m-d H:i:s') : Carbon::parse($data['observed_on'])->setTime(12, 0)->format('Y-m-d H:i:s'),
            'regular_price' => round((float) $data['regular_price'], 2),
            'promo_price' => isset($data['promo_price']) ? round((float) $data['promo_price'], 2) : null,
            'promo_start' => $data['promo_start'] ?? null,
            'promo_end' => $data['promo_end'] ?? null,
            'region' => $data['region'] ?? null,
            'provider' => ManualRetailPriceProvider::KEY,
            'evidence_type' => 'manual',
            'evidence_url' => $evidenceUrl,
            'evidence_path' => $path ?: null,
            'entered_by' => $request->user()->id,
            'note' => $data['note'] ?? null,
        ]);

        return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'add'])->with('status', __('Price saved.'));
    }

    public function importEntries(Request $request, RetailCsvParser $parser, RetailPriceStore $store): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt,xlsx,xls']]);

        try {
            $rows = $parser->retail($request->file('file')->getRealPath());
        } catch (RuntimeException $e) {
            return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'add'])->with('error', $e->getMessage());
        }

        DB::transaction(function () use ($rows, $store, $request) {
            foreach ($rows as $row) {
                $id = $store->listing(['provider' => ManualRetailPriceProvider::KEY] + array_intersect_key($row, array_flip(['retailer', 'channel', 'title', 'url', 'retailer_product_id', 'units_per_pack', 'sku', 'gtin'])));
                $store->recordEntry($id, [
                    'observed_at' => $row['observed_at'] ?? now()->format('Y-m-d H:i:s'),
                    'regular_price' => $row['regular_price'], 'promo_price' => $row['promo_price'],
                    'promo_start' => $row['promo_start'], 'promo_end' => $row['promo_end'], 'region' => $row['region'],
                    'provider' => ManualRetailPriceProvider::KEY, 'evidence_type' => 'import', 'evidence_url' => $row['url'], 'entered_by' => $request->user()->id,
                ]);
            }
        });

        return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'add'])->with('status', trans_choice(':n price imported.|:n prices imported.', count($rows), ['n' => count($rows)]));
    }

    public function saveCostco(Request $request, RetailPriceStore $store): RedirectResponse
    {
        $this->adminOnly($request);
        $data = $request->validate([
            'item_number' => ['required', 'string', 'max:80'],
            'title' => ['required', 'string', 'max:255'],
            'units_per_pack' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'warehouse_regular' => ['nullable', 'required_without:costco_ca_price', 'numeric', 'gt:0', 'max:100000'],
            'warehouse_promo' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'promo_start' => ['nullable', 'date'],
            'promo_end' => ['nullable', 'date', 'after_or_equal:promo_start'],
            'costco_ca_price' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'url' => ['nullable', 'url:http,https', 'max:500'],
        ]);

        $store->costcoItem([
            'item_number' => trim($data['item_number']), 'title' => trim($data['title']), 'units_per_pack' => $data['units_per_pack'] ?? null,
            'warehouse_regular' => isset($data['warehouse_regular']) ? round((float) $data['warehouse_regular'], 2) : null,
            'warehouse_promo' => isset($data['warehouse_promo']) ? round((float) $data['warehouse_promo'], 2) : null,
            'promo_start' => $data['promo_start'] ?? null, 'promo_end' => $data['promo_end'] ?? null,
            'costco_ca_price' => isset($data['costco_ca_price']) ? round((float) $data['costco_ca_price'], 2) : null,
            'url' => $data['url'] ?? null,
        ], 'manual', $request->user()->id, now()->format('Y-m-d H:i:s'));

        return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'costco'])->with('status', __('Costco item :n saved.', ['n' => $data['item_number']]));
    }

    public function importCostco(Request $request, RetailCsvParser $parser, RetailPriceStore $store): RedirectResponse
    {
        $this->adminOnly($request);
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt,xlsx,xls']]);

        try {
            $items = $parser->costco($request->file('file')->getRealPath());
        } catch (RuntimeException $e) {
            return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'costco'])->with('error', $e->getMessage());
        }

        $at = now()->format('Y-m-d H:i:s');
        DB::transaction(function () use ($items, $store, $request, $at) {
            foreach ($items as $item) {
                $store->costcoItem($item, 'import', $request->user()->id, $at);
            }
        });

        return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'costco'])->with('status', trans_choice(':n Costco item imported.|:n Costco items imported.', count($items), ['n' => count($items)]));
    }

    public function storeMatch(Request $request): RedirectResponse
    {
        $data = $this->validateMatch($request, [
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'retailer_listing_id' => ['required', 'integer', Rule::exists('retailer_listings', 'id')],
        ]);

        $key = ['product_id' => $data['product_id'], 'retailer_listing_id' => $data['retailer_listing_id']];
        DB::table('retailer_product_matches')->updateOrInsert($key, $this->verifiedValues($request, $data) + ['suggested_by' => null, 'created_at' => now()]);

        return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'matches'])->with('status', __('Match saved and verified.'));
    }

    public function verifyMatch(Request $request, int $match): RedirectResponse
    {
        $row = DB::table('retailer_product_matches')->where('id', $match)->first() ?? abort(404);
        $data = $this->validateMatch($request);
        DB::table('retailer_product_matches')->where('id', $row->id)->update($this->verifiedValues($request, $data));

        return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'matches'])->with('status', __('Match verified as :type.', ['type' => mb_strtolower(self::EQUIVALENCE[$data['equivalence_type']])]));
    }

    public function rejectMatch(Request $request, int $match): RedirectResponse
    {
        $updated = DB::table('retailer_product_matches')->where('id', $match)->update([
            'match_status' => 'rejected', 'verified_by' => $request->user()->id, 'verified_at' => now(), 'updated_at' => now(),
        ]);
        abort_if($updated === 0, 404);

        return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'matches'])->with('status', __('Not a match. It won\'t be suggested again.'));
    }

    public function endMatch(Request $request, int $match): RedirectResponse
    {
        $updated = DB::table('retailer_product_matches')->where('id', $match)->where('match_status', 'verified')
            ->update(['valid_to' => today()->toDateString(), 'updated_at' => now()]);
        abort_if($updated === 0, 404);

        return redirect()->route('tools.pricing-intelligence.retailers.index', ['tab' => 'matches'])->with('status', __('Match ended today. Earlier price events keep it.'));
    }

    public function evidence(int $observation): StreamedResponse
    {
        $path = DB::table('retailer_price_observations')->where('id', $observation)->value('evidence_path');
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    /** @return array<string, mixed> */
    private function pricesTab(Request $request): array
    {
        $retailer = (string) $request->query('retailer', '');
        $showInactive = $request->boolean('inactive');
        $listings = DB::table('retailer_listings')
            ->when($retailer !== '', fn ($q) => $q->where('retailer', $retailer))
            ->when(! $showInactive, fn ($q) => $q->where('active', true))
            ->orderBy('retailer')->orderBy('title')->get();

        return [
            'listings' => $listings,
            'latest' => $this->latestObservations($listings->pluck('id')),
            'matchesByListing' => DB::table('retailer_product_matches')
                ->join('products', 'products.id', '=', 'retailer_product_matches.product_id')
                ->whereIn('retailer_product_matches.retailer_listing_id', $listings->pluck('id'))
                ->whereIn('retailer_product_matches.match_status', ['verified', 'probable', 'needs_review'])
                ->whereNull('retailer_product_matches.valid_to')
                ->get(['retailer_product_matches.*', 'products.asin', 'products.title as product_title'])
                ->groupBy('retailer_listing_id'),
            'retailers' => DB::table('retailer_listings')->distinct()->orderBy('retailer')->pluck('retailer'),
            'filters' => ['retailer' => $retailer, 'inactive' => $showInactive],
        ];
    }

    /** @return array<string, mixed> */
    private function matchesTab(): array
    {
        $columns = ['retailer_product_matches.*', 'products.asin', 'products.sku as product_sku', 'products.title as product_title',
            'retailer_listings.retailer', 'retailer_listings.channel', 'retailer_listings.title as listing_title', 'retailer_listings.url',
            'retailer_listings.sku as listing_sku', 'retailer_listings.gtin', 'retailer_listings.units_per_pack as listing_units', 'users.name as verifier'];
        $base = fn () => DB::table('retailer_product_matches')
            ->join('products', 'products.id', '=', 'retailer_product_matches.product_id')
            ->join('retailer_listings', 'retailer_listings.id', '=', 'retailer_product_matches.retailer_listing_id')
            ->leftJoin('users', 'users.id', '=', 'retailer_product_matches.verified_by');

        $queue = $base()->whereIn('retailer_product_matches.match_status', ['probable', 'needs_review'])->orderBy('products.title')->get($columns);
        $units = DB::table('product_unit_specs')->whereNull('valid_to')->whereIn('asin', $queue->pluck('asin'))->pluck('units_per_pack', 'asin');

        return [
            'queue' => $queue->map(function ($m) use ($units) {
                $amazon = $units[$m->asin] ?? null;
                $m->suggested_ratio = $m->listing_units && $amazon ? round($m->listing_units / $amazon, 4) : null;
                // A SKU or barcode can match across pack sizes: then the likely answer is a pack, not exact.
                $m->default_type = $m->suggested_ratio !== null && abs($m->suggested_ratio - 1) > 0.0001 ? 'equivalent_pack' : $m->equivalence_type;

                return $m;
            }),
            'verified' => $base()->where('retailer_product_matches.match_status', 'verified')
                ->orderByRaw('retailer_product_matches.valid_to is not null')->orderBy('products.title')->get($columns),
            'products' => DB::table('products')->where('active', true)->orderBy('title')->get(['id', 'asin', 'title']),
            // What the crawlers found that nobody has matched or rejected yet.
            'unmatched' => DB::table('retailer_listings')->where('active', true)
                ->whereIn('provider', DB::table('retailer_price_observations')->where('evidence_type', 'page')->distinct()->pluck('provider'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('retailer_product_matches')->whereColumn('retailer_product_matches.retailer_listing_id', 'retailer_listings.id'))
                ->orderBy('retailer')->orderBy('title')->get(['id', 'retailer', 'title', 'url', 'created_at']),
            'allListings' => DB::table('retailer_listings')->where('active', true)->orderBy('retailer')->orderBy('title')->get(['id', 'retailer', 'channel', 'title']),
        ];
    }

    /** @return array<string, mixed> */
    private function costcoTab(Request $request): array
    {
        $listings = DB::table('retailer_listings')->where('provider', CostcoRetailPriceProvider::KEY)->orderBy('title')->get();
        $latest = $this->latestObservations($listings->pluck('id'));
        $items = $listings->groupBy('retailer_product_id')->map(function (Collection $byChannel, $item) use ($latest) {
            $warehouse = $byChannel->firstWhere('channel', 'warehouse');
            $online = $byChannel->firstWhere('channel', 'online');

            return (object) [
                'item_number' => (string) $item,
                'title' => ($warehouse ?? $online)->title,
                'units_per_pack' => ($warehouse ?? $online)->units_per_pack,
                'url' => $online?->url,
                'warehouse' => $warehouse ? ($latest[$warehouse->id] ?? null) : null,
                'online' => $online ? ($latest[$online->id] ?? null) : null,
            ];
        })->sortBy('title')->values();

        $editing = $request->query('item') === null ? null : $items->firstWhere('item_number', (string) $request->query('item'));

        return ['items' => $items, 'editing' => $editing];
    }

    /** @return array<string, mixed> */
    private function addTab(): array
    {
        return [
            'manualListings' => DB::table('retailer_listings')->where('provider', ManualRetailPriceProvider::KEY)->orderBy('retailer')->orderBy('title')->get(['id', 'retailer', 'channel', 'title']),
            'recent' => DB::table('retailer_price_observations')
                ->join('retailer_listings', 'retailer_listings.id', '=', 'retailer_price_observations.retailer_listing_id')
                ->leftJoin('users', 'users.id', '=', 'retailer_price_observations.entered_by')
                ->whereIn('retailer_price_observations.evidence_type', ['manual', 'import'])
                ->orderByDesc('retailer_price_observations.id')->limit(50)
                ->get(['retailer_price_observations.*', 'retailer_listings.retailer', 'retailer_listings.channel', 'retailer_listings.title', 'users.name as entered_by_name']),
        ];
    }

    /**
     * The latest observation of each listing, by when it was first seen.
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, object>
     */
    private function latestObservations(Collection $ids): Collection
    {
        if ($ids->isEmpty()) {
            return collect();
        }

        return DB::table('retailer_price_observations')->whereIn('retailer_listing_id', $ids)
            ->orderByDesc('observed_at')->orderByDesc('id')->get()
            ->unique('retailer_listing_id')->keyBy('retailer_listing_id');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function validateMatch(Request $request, array $extra = []): array
    {
        return $request->validate($extra + [
            'equivalence_type' => ['required', Rule::in(array_keys(self::EQUIVALENCE))],
            'pack_ratio' => ['nullable', 'required_if:equivalence_type,equivalent_pack', 'numeric', 'gt:0', 'max:1000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
    }

    /** @return array<string, mixed> */
    private function verifiedValues(Request $request, array $data): array
    {
        return [
            'equivalence_type' => $data['equivalence_type'],
            'match_status' => 'verified',
            'pack_ratio' => $data['equivalence_type'] === 'equivalent_pack' ? round((float) $data['pack_ratio'], 4) : null,
            'verified_by' => $request->user()->id,
            'verified_at' => now(),
            // The products were the same before anyone looked, so a verified
            // match also explains earlier events; ending it sets valid_to.
            'valid_from' => null,
            'valid_to' => null,
            'note' => $data['note'] ?? null,
            'updated_at' => now(),
        ];
    }

    private function adminOnly(Request $request): void
    {
        abort_unless($request->user()->hasRole('admin'), 403);
    }
}
