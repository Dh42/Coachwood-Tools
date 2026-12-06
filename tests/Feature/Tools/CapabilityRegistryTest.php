<?php

namespace Tests\Feature\Tools;

use App\Amazon\Probe\Capability;
use App\Amazon\Probe\CapabilityRegistry;
use App\Amazon\Probe\ProbeCatalog;
use App\Models\AmazonCapability;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The capability registry screen (spec 6 layer 2; screen inventory, Data).
 * Every value is made up.
 */
class CapabilityRegistryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 12:00:00');
    }

    private function viewer(): User
    {
        return User::factory()->create()->assignRole('user')->givePermissionTo('tool.data-reliability');
    }

    private function store(string $key, string $status, array $extra = []): void
    {
        AmazonCapability::query()->create($extra + [
            'key' => $key, 'label' => 'Made-up label', 'family' => 'report', 'account' => 'vendor', 'marketplace_id' => 'A2EUQ1WTGCTBG2',
            'status' => $status, 'notes' => ['wanted_for' => 'Made-up use'], 'probed_at' => '2026-11-26 15:16:00',
        ]);
    }

    public function test_it_needs_the_data_reliability_permission_and_lists_every_capability_as_untested_before_a_probe(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('user'))->get('/tools/data-reliability/capabilities')->assertForbidden();

        $response = $this->actingAs($this->viewer())->get('/tools/data-reliability/capabilities')->assertOk()
            ->assertSee('No probe results on this server yet')
            ->assertSee('Finance Remittance getRemittanceHeaders, last 90 days')
            ->assertSee('Upload of the Vendor Central remittance export.');
        $this->assertSame(count(ProbeCatalog::build(CarbonImmutable::now())), substr_count($response->getContent(), 'untested</span>'));

        $this->actingAs($this->viewer())->get('/tools/data-reliability')->assertOk()
            ->assertSee(route('tools.data-reliability.capabilities.index'), false);
    }

    public function test_stored_results_are_counted_with_their_errors_uses_and_retired_capabilities(): void
    {
        $this->store('report.inventory_manufacturing', 'pass', ['row_count' => 120]);
        $this->store('report.promotions', 'partial', ['fields_rejected' => ['madeUpField']]);
        $this->store('api.finance_remittance_headers', 'role_missing', ['http_status' => 403, 'error_code' => 'Unauthorized', 'error_message' => 'Access to requested resource is denied.']);
        $this->store('report.made_up_retired', 'fail', ['label' => 'A capability the probe dropped']);

        $this->actingAs($this->viewer())->get('/tools/data-reliability/capabilities')->assertOk()
            ->assertDontSee('No probe results on this server yet')
            ->assertSeeInOrder(['Pass', '1', 'Partial or empty', '1', 'Can&#039;t be used', '2'], false)
            ->assertSee('HTTP 403 · Unauthorized')
            ->assertSee('1 field rejected')
            ->assertSee('Daily inventory feed (amazon:ingest vendor-inventory-daily)')
            ->assertSee('Checked before each pull')
            ->assertSee('A capability the probe dropped')
            ->assertSee('no longer probed')
            ->assertSee('Last probe Nov 26, 2026 15:16');
    }

    public function test_the_detail_page_shows_fields_notes_and_what_relies_on_it(): void
    {
        $this->store('data_kiosk.product_availability', 'partial', [
            'family' => 'data_kiosk', 'row_count' => 40,
            'fields_requested' => ['productAvailability.sourceableROOS', 'productAvailability.madeUpField'],
            'fields_rejected' => ['productAvailability.madeUpField'],
            'field_stats' => [
                'productAvailability.sourceableROOS' => ['type' => 'float', 'non_empty' => 38, 'empty_rate' => 0.05, 'zero_rate' => 0.5, 'has_negative' => false, 'range' => [0, 0.9]],
                'currencyCode' => ['type' => 'string', 'non_empty' => 40, 'empty_rate' => 0.0, 'values' => ['CAD' => 40]],
            ],
            'notes' => ['wanted_for' => 'Made-up use', 'request' => 'manufacturingView, WEEK', 'fields_never_filled' => ['productAvailability.ultraFastTrack']],
        ]);

        $this->actingAs($this->viewer())->get('/tools/data-reliability/capabilities/data_kiosk.product_availability')->assertOk()
            ->assertSee('Returned data after Amazon rejected some fields')
            ->assertSee('Rejected by Amazon:')->assertSee('productAvailability.madeUpField')
            ->assertSee('Accepted but never filled:')->assertSee('productAvailability.ultraFastTrack')
            ->assertSeeInOrder(['productAvailability.sourceableROOS', 'float', '38', '5%', '50%', '0 to 0.9'])
            ->assertSee('CAD (40)')
            ->assertSee('manufacturingView, WEEK')
            ->assertSee('Weekly traffic feed (amazon:ingest weekly-traffic)')
            ->assertSee('amazon:probe --only=data_kiosk.product_availability');

        $this->actingAs($this->viewer())->get('/tools/data-reliability/capabilities/report.traffic')->assertOk()
            ->assertSee('Not probed on this server yet');
        $this->actingAs($this->viewer())->get('/tools/data-reliability/capabilities/report.nothing_here')->assertNotFound();
    }

    public function test_the_uses_list_covers_exactly_the_probes_catalog_and_every_gated_feed(): void
    {
        $catalog = collect(ProbeCatalog::build(CarbonImmutable::now()))->map(fn (Capability $c) => $c->key)->sort()->values()->all();

        $this->assertSame($catalog, collect(array_keys(CapabilityRegistry::USES))->sort()->values()->all());
        $this->assertSame(['api.vendor_orders_by_code' => ['purchase-orders', 'open-purchase-orders'], 'report.inventory_manufacturing' => ['vendor-inventory-daily']],
            collect(CapabilityRegistry::gatedKeys())->sortKeys()->all());
        foreach (array_keys(CapabilityRegistry::gatedKeys()) as $key) {
            $this->assertNotSame([], CapabilityRegistry::USES[$key]['used_by'], "{$key} gates a feed, so it must say what uses it");
        }
    }
}
