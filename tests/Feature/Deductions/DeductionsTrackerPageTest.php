<?php

namespace Tests\Feature\Deductions;

use App\Deductions\RemittanceStore;
use App\Models\DeductionRule;
use App\Models\NrpDeductionRate;
use App\Models\NrpParams;
use App\Models\Remittance;
use App\Models\RemittanceLine;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

/**
 * The Deductions Tracker page (Phase 4, batch 2; spec 12.1): who changes
 * what, the export upload, the category rules, and the actual rates on Net
 * Realized Price. Every value is invented.
 */
class DeductionsTrackerPageTest extends TestCase
{
    use RefreshDatabase, WeeklyCosts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-02 12:00:00');
        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
    }

    private function user(string $role = 'user', array $tools = ['deductions-tracker']): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        foreach ($tools as $slug) {
            $user->givePermissionTo(Tool::where('slug', $slug)->firstOrFail()->permissionName());
        }

        return $user;
    }

    /** Three months of payments: $10,000 invoiced a month, with shortages, co-op and early pay. */
    private function payments(): void
    {
        $store = app(RemittanceStore::class);
        foreach (['2026-09-15' => 100, '2026-10-15' => 100, '2026-11-15' => 400] as $date => $shortage) {
            $store->save(['source_key' => 'api:'.$date, 'source' => 'api', 'unique_payment_id' => $date, 'payment_number' => 'P'.$date, 'payment_date' => $date, 'payment_amount' => 0, 'remittance_status' => 'SUCCESSFUL'], [
                ['invoice_number' => 'INV-'.$date, 'amount' => 10000, 'terms_discount' => 200, 'description' => 'Invoice'],
                ['invoice_number' => 'SCR-'.$date, 'amount' => -$shortage, 'description' => 'Shortage claim'],
                ['invoice_number' => 'CO-'.$date, 'amount' => -300, 'description' => 'Co-op accrual'],
                ['invoice_number' => 'X-'.$date, 'amount' => -50, 'description' => 'Made-up fee'],
            ]);
        }
    }

    public function test_access_needs_the_tool_permission_and_every_tab_renders_empty_and_with_data(): void
    {
        $this->actingAs($this->user(tools: []))->get(route('tools.deductions-tracker.index'))->assertForbidden();

        $admin = $this->user('admin');
        $this->actingAs($admin)->get(route('tools.deductions-tracker.index'))->assertOk()->assertSee('No payments yet');
        foreach (['rules', 'sources'] as $tab) {
            $this->actingAs($admin)->get(route('tools.deductions-tracker.index', ['tab' => $tab]))->assertOk();
        }

        $this->payments();
        $this->actingAs($admin)->get(route('tools.deductions-tracker.index'))->assertOk()
            ->assertSee('Deduction rate by month')->assertSee('4.00%', false)->assertSee('2.00%', false);
        $this->actingAs($admin)->get(route('tools.deductions-tracker.index', ['tab' => 'undisputed']))->assertOk()->assertSee('SCR-2026-09-15')->assertDontSee('CO-2026-09-15');
        $this->actingAs($admin)->get(route('tools.deductions-tracker.index', ['tab' => 'lines', 'month' => '2026-11', 'category' => 'shortage']))->assertOk()
            ->assertSee('SCR-2026-11-15')->assertDontSee('SCR-2026-10-15');
        $this->actingAs($admin)->get(route('tools.deductions-tracker.index', ['tab' => 'rules']))->assertOk()->assertSee('Made-up fee')->assertSee('Add a rule');
        $this->actingAs($admin)->get(route('tools.deductions-tracker.index', ['tab' => 'sources']))->assertOk()->assertSee('Upload the Vendor Central remittance export');
    }

    public function test_anyone_with_access_records_a_dispute_but_only_an_admin_changes_a_category(): void
    {
        $this->payments();
        $user = $this->user();
        $line = RemittanceLine::where('invoice_number', 'SCR-2026-11-15')->first();

        $this->actingAs($user)->post(route('tools.deductions-tracker.lines.update', $line->id), ['dispute_status' => 'disputed', 'dispute_note' => 'Case 123 made up'])->assertRedirect();
        $line->refresh();
        $this->assertSame(['disputed', 'Case 123 made up', $user->id], [$line->dispute_status, $line->dispute_note, $line->dispute_updated_by]);

        $this->actingAs($user)->post(route('tools.deductions-tracker.lines.update', $line->id), ['dispute_status' => 'disputed', 'category' => 'chargeback'])->assertForbidden();
        $this->actingAs($this->user('admin'))->post(route('tools.deductions-tracker.lines.update', $line->id), ['category' => 'chargeback'])->assertRedirect();
        $line->refresh();
        $this->assertSame(['chargeback', 'manual', 'disputed'], [$line->category, $line->category_source, $line->dispute_status], 'a status someone set is kept');

        $this->actingAs($user)->post(route('tools.deductions-tracker.rules.store'), ['field' => 'description', 'match' => 'contains', 'pattern' => 'fee', 'category' => 'chargeback', 'priority' => 1])->assertForbidden();
        $this->actingAs($user)->post(route('tools.deductions-tracker.upload'), ['file' => UploadedFile::fake()->createWithContent('r.csv', "a,b\n")])->assertForbidden();
    }

    public function test_an_admins_rule_re_sorts_every_line_not_set_by_hand(): void
    {
        $this->payments();
        $admin = $this->user('admin');
        $manual = RemittanceLine::where('invoice_number', 'X-2026-09-15')->first();
        $manual->update(['category' => 'return', 'category_source' => 'manual']);

        $this->actingAs($admin)->post(route('tools.deductions-tracker.rules.store'), ['field' => 'description', 'match' => 'starts_with', 'pattern' => 'made-up', 'category' => 'chargeback', 'priority' => 1])
            ->assertRedirect()->assertSessionHas('status', 'Rule added. 2 lines changed category.');

        $this->assertSame(['chargeback', 'chargeback', 'return'], RemittanceLine::where('invoice_number', 'like', 'X-%')->orderBy('invoice_number')->pluck('category')->reverse()->values()->all());
        $rule = DeductionRule::where('pattern', 'made-up')->first();

        $this->actingAs($admin)->post(route('tools.deductions-tracker.rules.destroy', $rule))->assertRedirect();
        $this->assertSame(2, RemittanceLine::where('invoice_number', 'like', 'X-%')->where('category', 'other')->count());
    }

    public function test_an_admin_uploads_the_vendor_central_export(): void
    {
        $csv = "Remittance report,made up\n"
            ."Payment Number,Payment Date,Invoice Number,Invoice Date,Description,Invoice Amount,Terms Discount Taken,Amount Paid\n"
            ."PAY-1,2026-11-10,INV-9,2026-10-01,Invoice,\"1,000.00\",20.00,980.00\n"
            ."PAY-1,2026-11-10,SCR-9,2026-10-05,Shortage claim,(75.50),,(75.50)\n"
            ."PAY-2,11/20/2026,CO-9,2026-10-07,Co-op accrual,-40,,-40\n";

        $this->actingAs($this->user('admin'))->post(route('tools.deductions-tracker.upload'), ['file' => UploadedFile::fake()->createWithContent('remittance.csv', $csv)])
            ->assertRedirect()->assertSessionHas('status', '2 payment(s) with 3 line(s) read from the file.');

        $this->assertSame(['upload:PAY-1', 'upload:PAY-2'], Remittance::orderBy('source_key')->pluck('source_key')->all());
        $this->assertSame('2026-11-20', Remittance::where('payment_number', 'PAY-2')->first()->payment_date->toDateString());
        $shortage = RemittanceLine::where('invoice_number', 'SCR-9')->first();
        $this->assertSame(['shortage', -75.5], [$shortage->category, $shortage->amount]);
        $this->assertEquals(20.0, RemittanceLine::where('invoice_number', 'INV-9')->value('terms_discount'));
    }

    public function test_an_export_without_the_needed_columns_is_refused_with_the_columns_it_has(): void
    {
        $this->actingAs($this->user('admin'))->post(route('tools.deductions-tracker.upload'), ['file' => UploadedFile::fake()->createWithContent('x.csv', "Foo,Bar\n1,2\n")])
            ->assertRedirect()->assertSessionHas('error', 'No invoice number and amount columns in the first ten rows. Columns found: Foo, Bar.');
        $this->assertSame(0, Remittance::count());
    }

    public function test_net_realized_price_shows_the_actual_rates_beside_the_rate_boxes(): void
    {
        NrpParams::create(['effective_from' => now(), 'owner' => 'Marketplace', 'unit_basis' => 'received', 'lump_sum_allocation_method' => 'pro_rata_units',
            'variance_threshold_pct' => 15, 'below_cogs_alert_enabled' => true, 'reason' => 'made up']);
        foreach (['freight', 'damage', 'marketing', 'coop', 'early_pay'] as $order => $key) {
            NrpDeductionRate::create(['rate_key' => $key, 'rate_pct' => 1, 'base_type' => 'gross', 'display_order' => $order, 'effective_from' => now(), 'reason' => 'made up']);
        }
        $this->weeklyCost(['asin' => 'B0MADEUP01', 'period_start' => '2026-11-15', 'period_end' => '2026-11-21', 'shipped_units' => 10, 'shipped_revenue' => 300, 'shipped_cogs' => 200, 'effective_contra_cogs' => 20]);
        $user = $this->user('admin', ['deductions-tracker', 'net-realized-price']);
        $this->actingAs($user)->get(route('tools.net-realized-price.index'))->assertOk()->assertSee('Actual rates appear here once');

        $this->payments();
        // Sep–Nov: invoiced $30,000; co-op $900 (3.00%); early pay $600 (2.00%); shortages $600 + other $150 have no box (2.50%).
        $this->actingAs($user)->get(route('tools.net-realized-price.index'))->assertOk()
            ->assertSee('Actual: 3.00%', false)->assertSee('Actual: 2.00%', false)->assertSee('uncategorised): 2.50%', false);
    }
}
