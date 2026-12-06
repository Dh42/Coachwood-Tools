<?php

namespace App\Amazon\Probe;

use App\Amazon\Ingestion\SourceRegistry;
use App\Models\AmazonCapability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The capability registry screen (spec 6 layer 2, 14 screen inventory): every
 * capability `amazon:probe` tries, with its last result, what in this app
 * relies on it and the spec's fallback if it fails. Read-only; nothing here
 * calls Amazon.
 *
 * USES is written by hand from the code and spec section 8 "To probe". A test
 * keeps its keys in step with ProbeCatalog.
 */
final class CapabilityRegistry
{
    /** Statuses that mean the capability can't be built on. */
    public const BLOCKED = ['role_missing', 'fail', 'timeout', 'rate_limited'];

    /** Statuses that mean it hasn't been answered yet. */
    public const UNANSWERED = ['untested', 'skipped'];

    public const STATUS_HELP = [
        'pass' => 'Returned data',
        'partial' => 'Returned data after Amazon rejected some fields',
        'empty' => 'Worked, but no data for the period',
        'role_missing' => 'HTTP 401 or 403: the app lacks the role, or the API is closed to this account',
        'rate_limited' => 'HTTP 429 twice',
        'fail' => 'Any other error',
        'timeout' => 'Not finished within 45 minutes',
        'skipped' => 'Not attempted',
        'untested' => 'Not probed on this server yet',
    ];

    private const INVENTORY_FALLBACK = 'Open PO units computed from purchase order lines. Lead time stays a setting.';

    private const DEFERRED = 'None needed: deferred (spec section 5).';

    /** @var array<string, array{used_by: list<string>, fallback: ?string}> */
    public const USES = [
        'report.inventory_manufacturing' => ['used_by' => ['Daily inventory feed (amazon:ingest vendor-inventory-daily)', 'Aged stock in price-drop explanations'], 'fallback' => self::INVENTORY_FALLBACK],
        'report.inventory_sourcing' => ['used_by' => [], 'fallback' => self::INVENTORY_FALLBACK],
        'report.traffic' => ['used_by' => [], 'fallback' => 'Data Kiosk weekly traffic, which already works.'],
        'report.net_ppm' => ['used_by' => [], 'fallback' => 'Data Kiosk weekly costs, which already work.'],
        'report.real_time_sales' => ['used_by' => [], 'fallback' => self::DEFERRED],
        'report.real_time_inventory' => ['used_by' => [], 'fallback' => self::DEFERRED],
        'report.real_time_traffic' => ['used_by' => [], 'fallback' => self::DEFERRED],
        'report.promotions' => ['used_by' => ['Promotions pull (promotions:pull)', 'Funded promotions in price-drop explanations'], 'fallback' => 'Deal Funding asks logged by hand.'],
        'report.coupons' => ['used_by' => ['Promotions pull (promotions:pull)', 'Funded promotions in price-drop explanations'], 'fallback' => 'Deal Funding asks logged by hand.'],
        'report.brand_search_terms' => ['used_by' => [], 'fallback' => self::DEFERRED],
        'report.brand_market_basket' => ['used_by' => [], 'fallback' => self::DEFERRED],
        'data_kiosk.product_availability' => ['used_by' => ['Weekly traffic feed (amazon:ingest weekly-traffic): out-of-stock rate and sell-through'], 'fallback' => 'None: the probe settles whether sourceableROOS is a 0 to 1 fraction or a percentage.'],
        'data_kiosk.sourcing_manufacturing' => ['used_by' => ['History grab (amazon:history-grab)'], 'fallback' => 'The inventory report (Reports API), which already works.'],
        'data_kiosk.sourcing_sourcing_view' => ['used_by' => [], 'fallback' => 'The inventory report (Reports API), which already works.'],
        'data_kiosk.forecasting' => ['used_by' => [], 'fallback' => "Amazon's forecast report (Reports API), which already works."],
        'data_kiosk.orders' => ['used_by' => ['History grab (amazon:history-grab)'], 'fallback' => null],
        'data_kiosk.vendor_codes' => ['used_by' => ['History grab (amazon:history-grab)'], 'fallback' => null],
        'data_kiosk.daily' => ['used_by' => ['Daily Data Kiosk feed (amazon:ingest data-kiosk-daily)', 'History grab (amazon:history-grab)'], 'fallback' => 'The daily sales report for units and revenue; weekly Data Kiosk for the rest.'],
        'data_kiosk.history_2023' => ['used_by' => [], 'fallback' => 'Use the history that exists (spec 9.3).'],
        'data_kiosk.customer_returns' => ['used_by' => ['Daily Data Kiosk feed (amazon:ingest data-kiosk-daily)', 'History grab (amazon:history-grab)'], 'fallback' => null],
        'api.finance_remittance_headers' => ['used_by' => ['Deductions pull (deductions:pull)'], 'fallback' => 'Upload of the Vendor Central remittance export.'],
        'api.finance_remittance_detail' => ['used_by' => ['Deductions pull (deductions:pull)'], 'fallback' => 'Upload of the Vendor Central remittance export.'],
        'api.vendor_orders_by_code' => ['used_by' => ['Purchase order feeds (amazon:ingest purchase-orders, open-purchase-orders)'], 'fallback' => null],
        'api.seller_marketplaces' => ['used_by' => [], 'fallback' => null],
        'api.seller_offers_ca' => ['used_by' => ['Other-seller scan (pricing:offers-scan)', 'Other sellers in price-drop explanations'], 'fallback' => null],
    ];

    /**
     * Every capability in the probe's catalog, then any stored row the
     * catalog no longer has, in catalog order.
     *
     * @return Collection<int, object>
     */
    public static function all(?CarbonImmutable $now = null): Collection
    {
        $stored = AmazonCapability::query()->get()->toBase()->keyBy('key');
        $gated = self::gatedKeys();

        $rows = collect(ProbeCatalog::build($now ?? CarbonImmutable::now()))
            ->map(fn (Capability $c) => self::row($c->key, $c->label, $c->wantedFor, $c->family, $c->account, $stored->get($c->key), $gated, true));

        $retired = $stored->except($rows->pluck('key')->all())->sortKeys()
            ->map(fn (AmazonCapability $s) => self::row($s->key, $s->label, $s->notes['wanted_for'] ?? null, $s->family, $s->account, $s, $gated, false));

        return $rows->concat($retired->values())->values();
    }

    public static function find(string $key, ?CarbonImmutable $now = null): ?object
    {
        return self::all($now)->firstWhere('key', $key);
    }

    /**
     * Capability keys an ingestion feed checks before each pull, with the
     * feeds that check them. A "role missing" result stops those feeds.
     *
     * @return array<string, list<string>>
     */
    public static function gatedKeys(): array
    {
        $gated = [];
        foreach (SourceRegistry::all() as $source) {
            if ($source->capabilityKey() !== null) {
                $gated[$source->capabilityKey()][] = $source->key();
            }
        }

        return $gated;
    }

    /** @param  array<string, list<string>>  $gated */
    private static function row(string $key, string $label, ?string $wantedFor, string $family, string $account, ?AmazonCapability $s, array $gated, bool $inCatalog): object
    {
        $status = $s?->status ?? 'untested';
        $notes = collect($s?->notes ?? [])->except('wanted_for')->all();

        return (object) [
            'key' => $key,
            'label' => $label,
            'wanted_for' => $wantedFor,
            'family' => $family,
            'account' => $account,
            'status' => $status,
            'tone' => self::tone($status),
            'http_status' => $s?->http_status,
            'error_code' => $s?->error_code,
            'error_message' => $s?->error_message,
            'fields_requested' => $s?->fields_requested ?? [],
            'fields_rejected' => $s?->fields_rejected ?? [],
            'field_stats' => $s?->field_stats ?? [],
            'row_count' => $s?->row_count,
            'notes' => $notes,
            'probed_at' => $s?->probed_at,
            'in_catalog' => $inCatalog,
            'used_by' => self::USES[$key]['used_by'] ?? [],
            'fallback' => self::USES[$key]['fallback'] ?? null,
            'gates' => $gated[$key] ?? [],
        ];
    }

    public static function tone(string $status): string
    {
        return match (true) {
            $status === 'pass' => 'good',
            in_array($status, ['partial', 'empty'], true) => 'warn',
            in_array($status, self::UNANSWERED, true) => 'mute',
            default => 'bad',
        };
    }
}
