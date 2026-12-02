<?php

namespace Tests\Feature\ControlCentre;

use App\Models\Incident;
use App\Models\IncidentRule;
use App\Models\IncidentSignal;
use App\Models\Tool;
use App\Models\User;
use App\Notifications\ControlCentreDigestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Control Centre page (Phase 4, batch 1): who sees what, and only admins
 * change an incident or a rule (decision 2026-12-01). Every value is invented.
 */
class ControlCentrePageTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00:00');
        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'control-centre')->firstOrFail();
    }

    private function user(string $role = 'user'): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    private function incident(bool $shadow, string $asin = 'B0MADEUP01'): Incident
    {
        $incident = Incident::create(['asin' => $asin, 'subject_key' => 'asin:'.$asin, 'window_start' => '2026-11-30', 'window_end' => '2026-11-30',
            'primary_type' => 'stock_out', 'status' => 'open', 'weighted_exposure' => 1680, 'gross_at_risk' => 2800, 'rank_score' => 0.71,
            'rule_version' => 'stock_out@1', 'in_shadow' => $shadow, 'opened_at' => now()]);
        IncidentSignal::create(['incident_id' => $incident->id, 'signal_type' => 'stock_out', 'signal_key' => 'stock_out:'.$asin, 'rule_version' => 'stock_out@1',
            'summary' => 'Amazon runs out on Dec 5 (5 day(s)), with no PO due.', 'detected_at' => now(), 'last_seen_at' => now(), 'weighted_exposure' => 1680,
            'gross_at_risk' => 2800, 'urgency' => 0.64, 'quality' => 0.5, 'irreversibility' => 0.8, 'evidence_json' => ['lost_units' => 140], 'source_table' => 'stock_forecast']);

        return $incident;
    }

    public function test_access_needs_the_tool_permission(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.control-centre.index'))->assertForbidden();
    }

    public function test_every_tab_renders_empty_and_with_incidents(): void
    {
        $admin = $this->user('admin');
        foreach (['incidents', 'products', 'rules'] as $tab) {
            $this->actingAs($admin)->get(route('tools.control-centre.index', ['tab' => $tab]))->assertOk();
        }
        $this->actingAs($admin)->get(route('tools.control-centre.index'))->assertSee('No incidents');

        $incident = $this->incident(shadow: true);
        $this->actingAs($admin)->get(route('tools.control-centre.index'))->assertOk()
            ->assertSee('Projected Amazon stock-out')->assertSee('$1,680')->assertSee('shadow')->assertSee('only admins see it');
        $this->actingAs($admin)->get(route('tools.control-centre.show', $incident))->assertOk()
            ->assertSee('with no PO due')->assertSee('lost_units')->assertSee('Acknowledge');
        $this->actingAs($admin)->get(route('tools.control-centre.index', ['tab' => 'rules']))->assertOk()
            ->assertSee('Other-seller displacement')->assertSee('Send me a test digest');
    }

    public function test_incidents_from_shadow_rules_are_hidden_from_everyone_but_admins(): void
    {
        $user = $this->user();
        $hidden = $this->incident(shadow: true);
        $this->incident(shadow: false, asin: 'B0MADEUP02');

        $this->actingAs($user)->get(route('tools.control-centre.index'))->assertOk()->assertSee('B0MADEUP02')->assertDontSee('B0MADEUP01');
        $this->actingAs($user)->get(route('tools.control-centre.show', $hidden))->assertNotFound();
        $this->actingAs($user)->get(route('tools.control-centre.index', ['tab' => 'rules']))->assertOk()->assertDontSee('Send me a test digest');
    }

    public function test_only_an_admin_acknowledges_assigns_resolves_and_reopens(): void
    {
        $user = $this->user();
        $admin = $this->user('admin');
        $incident = $this->incident(shadow: false);

        foreach (['acknowledge', 'resolve', 'owner'] as $action) {
            $this->actingAs($user)->post(route('tools.control-centre.'.$action, $incident))->assertForbidden();
        }

        $this->actingAs($admin)->post(route('tools.control-centre.acknowledge', $incident))->assertRedirect();
        $this->assertSame('acknowledged', $incident->refresh()->status);
        $this->assertSame($admin->id, $incident->acknowledged_by);

        $this->actingAs($admin)->post(route('tools.control-centre.owner', $incident), ['owner_id' => $user->id])->assertRedirect();
        $this->assertSame($user->id, $incident->refresh()->owner_id);

        $this->actingAs($admin)->post(route('tools.control-centre.resolve', $incident), ['note' => 'Made-up PO raised'])->assertRedirect(route('tools.control-centre.index'));
        $incident->refresh();
        $this->assertSame(['resolved', $admin->id, 'Made-up PO raised'], [$incident->status, $incident->resolved_by, $incident->resolution_note]);

        $this->actingAs($admin)->post(route('tools.control-centre.reopen', $incident))->assertRedirect();
        $this->assertSame('open', $incident->refresh()->status);
    }

    public function test_an_admin_switches_a_rule_to_notifying_only_after_its_shadow_days(): void
    {
        $admin = $this->user('admin');
        $incident = $this->incident(shadow: true);
        IncidentRule::forKeys(['stock_out']);

        $this->actingAs($this->user())->post(route('tools.control-centre.rules.notify', 'stock_out'))->assertForbidden();
        $this->actingAs($admin)->post(route('tools.control-centre.rules.notify', 'stock_out'))->assertSessionHas('error');
        $this->assertNull(IncidentRule::where('rule_key', 'stock_out')->value('notifying_since'));

        IncidentRule::where('rule_key', 'stock_out')->update(['shadow_started_at' => now()->subDays(14)]);
        $this->actingAs($admin)->post(route('tools.control-centre.rules.notify', 'stock_out'))->assertSessionHas('status');
        $this->assertNotNull(IncidentRule::where('rule_key', 'stock_out')->value('notifying_since'));
        $this->assertFalse($incident->refresh()->in_shadow, 'its open incidents become visible at once');

        $this->actingAs($admin)->post(route('tools.control-centre.rules.shadow', 'stock_out'))->assertSessionHas('status');
        $this->assertNull(IncidentRule::where('rule_key', 'stock_out')->value('notifying_since'));
        $this->actingAs($admin)->post(route('tools.control-centre.rules.notify', 'nope'))->assertNotFound();
    }

    public function test_an_admin_sends_themself_a_test_digest_that_marks_nothing_sent(): void
    {
        Notification::fake();
        $admin = $this->user('admin');
        $incident = $this->incident(shadow: false);

        $this->actingAs($admin)->post(route('tools.control-centre.digest.test'))->assertSessionHas('status');

        Notification::assertSentOnDemand(ControlCentreDigestNotification::class, fn ($n, $c, $notifiable) => $n->test && $notifiable->routes['mail'] === $admin->email);
        $this->assertNull($incident->refresh()->notified_at);
    }
}
