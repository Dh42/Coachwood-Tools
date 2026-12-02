<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Incidents\Digest;
use App\Incidents\RuleSet;
use App\Models\ExceptionParams;
use App\Models\Incident;
use App\Models\IncidentRule;
use App\Models\Tool;
use App\Models\User;
use App\Notifications\ControlCentreDigestNotification;
use App\Services\ControlCentre\ProductCards;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;

/**
 * Control Centre (Phase 4, batch 1; spec 11.4, 11.5): the ranked incidents,
 * each incident's evidence, the old VC Birdseye's product cards, and the
 * rules with their shadow state.
 *
 * Only admins change an incident or a rule (decision 2026-12-01). Incidents
 * from rules still in shadow are seen by admins only.
 */
class ControlCentreController extends Controller
{
    public const TABS = ['incidents', 'products', 'rules'];

    public function index(Request $request, ProductCards $cards): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'incidents';
        $user = $request->user();
        $data = [
            'tab' => $tab, 'isAdmin' => $user->hasRole('admin'), 'labels' => RuleSet::labels(),
            'lastEvaluated' => collect([
                DB::table('scheduled_task_runs')->join('scheduled_tasks', 'scheduled_tasks.id', '=', 'scheduled_task_runs.scheduled_task_id')
                    ->where('scheduled_tasks.command', 'incidents:evaluate')->whereNotNull('scheduled_task_runs.finished_at')->max('scheduled_task_runs.finished_at'),
                DB::table('incident_signals')->max('last_seen_at'),
            ])->filter()->max(),
            'shadowCount' => Incident::unresolved()->where('in_shadow', true)->count(),
        ];

        return view('tools.control-centre.index', $data + match ($tab) {
            'incidents' => $this->incidents($request),
            'products' => $this->products($cards),
            'rules' => $this->rules(),
        });
    }

    /** @return array<string, mixed> */
    private function incidents(Request $request): array
    {
        $status = in_array($request->query('status'), ['unresolved', 'resolved', 'all'], true) ? $request->query('status') : 'unresolved';
        $type = array_key_exists((string) $request->query('type'), RuleSet::labels()) ? (string) $request->query('type') : null;
        $query = Incident::query()->visibleTo($request->user())->with(['product:id,asin,sku,title', 'owner:id,name', 'signals']);
        match ($status) {
            'unresolved' => $query->unresolved(),
            'resolved' => $query->where('status', 'resolved'),
            default => null,
        };
        if ($type !== null) {
            $query->whereHas('signals', fn ($q) => $q->where('signal_type', $type)->whereNull('cleared_at'));
        }
        $incidents = $status === 'resolved'
            ? $query->orderByDesc('resolved_at')->limit(200)->get()
            : $query->orderByRaw("CASE status WHEN 'resolved' THEN 1 ELSE 0 END")->orderByDesc('rank_score')->orderByDesc('id')->limit(200)->get();

        return ['incidents' => $incidents, 'status' => $status, 'type' => $type];
    }

    /** @return array<string, mixed> */
    private function products(ProductCards $cards): array
    {
        $all = $cards->allWithFlags();
        $flagCounts = array_fill_keys(ProductCards::FLAGS, 0);
        foreach ($all as $card) {
            foreach ($card['flags'] as $flag) {
                $flagCounts[$flag]++;
            }
        }
        $incidentsByAsin = Incident::unresolved()->visibleTo(request()->user())->whereNotNull('asin')->get(['id', 'asin', 'primary_type'])->groupBy('asin');

        return ['cards' => $all, 'flagCounts' => $flagCounts, 'incidentsByAsin' => $incidentsByAsin];
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        $rules = RuleSet::all();
        $states = IncidentRule::forKeys(array_keys($rules));
        $open = Incident::unresolved()->select('primary_type', DB::raw('COUNT(*) AS n'))->groupBy('primary_type')->pluck('n', 'primary_type');
        $resolved = Incident::where('status', 'resolved')->where('resolved_at', '>=', now()->subDays(30))->select('primary_type', DB::raw('COUNT(*) AS n'))->groupBy('primary_type')->pluck('n', 'primary_type');

        return [
            'rules' => $rules, 'states' => $states, 'openCounts' => $open, 'resolvedCounts' => $resolved, 'params' => ExceptionParams::current(),
            'recipients' => Digest::recipients(), 'digests' => DB::table('incident_digests')->orderByDesc('id')->limit(5)->get(),
        ];
    }

    public function show(Request $request, Incident $incident): View
    {
        abort_if($incident->in_shadow && ! $request->user()->hasRole('admin'), 404);
        $incident->load(['product', 'owner', 'resolver', 'acknowledger', 'signals']);
        $tool = Tool::where('slug', 'control-centre')->first();

        return view('tools.control-centre.show', [
            'incident' => $incident, 'labels' => RuleSet::labels(), 'isAdmin' => $request->user()->hasRole('admin'),
            'owners' => $tool === null ? collect() : User::whereNull('disabled_at')->orderBy('name')->get(['id', 'name', 'email'])
                ->filter(fn (User $u) => $u->hasRole('admin') || $u->can($tool->permissionName()))->values(),
        ]);
    }

    public function acknowledge(Request $request, Incident $incident): RedirectResponse
    {
        $this->adminOnly($request);
        abort_unless($incident->status === 'open', 422);
        $incident->update(['status' => 'acknowledged', 'acknowledged_at' => now(), 'acknowledged_by' => $request->user()->id]);

        return back()->with('status', __('Acknowledged.'));
    }

    public function assign(Request $request, Incident $incident): RedirectResponse
    {
        $this->adminOnly($request);
        $data = $request->validate(['owner_id' => ['nullable', 'integer', 'exists:users,id']]);
        $incident->update(['owner_id' => $data['owner_id'] ?? null]);

        return back()->with('status', $incident->owner_id ? __('Owner set.') : __('Owner removed.'));
    }

    public function resolve(Request $request, Incident $incident): RedirectResponse
    {
        $this->adminOnly($request);
        abort_if($incident->status === 'resolved', 422);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $incident->update(['status' => 'resolved', 'resolved_at' => now(), 'resolved_by' => $request->user()->id, 'resolution_note' => $data['note'] ?? null]);

        return redirect()->route('tools.control-centre.index')->with('status', __('Resolved. If a rule finds it again, it opens as a new incident.'));
    }

    public function reopen(Request $request, Incident $incident): RedirectResponse
    {
        $this->adminOnly($request);
        abort_unless($incident->status === 'resolved', 422);
        $incident->update(['status' => 'open', 'resolved_at' => null, 'resolved_by' => null, 'resolution_note' => null, 'all_clear_since' => null,
            'window_end' => now()->toDateString()]);

        return back()->with('status', __('Reopened.'));
    }

    public function startNotifying(Request $request, string $rule): RedirectResponse
    {
        $this->adminOnly($request);
        $state = $this->ruleState($rule);
        if (! $state->canStartNotifying(ExceptionParams::current())) {
            return back()->with('error', __('A rule notifies only after :d days in shadow.', ['d' => ExceptionParams::current()->shadow_days]));
        }
        $state->update(['notifying_since' => now(), 'notifying_by' => $request->user()->id]);
        Incident::unresolved()->whereHas('signals', fn ($q) => $q->where('signal_type', $rule)->whereNull('cleared_at'))->update(['in_shadow' => false]);

        return back()->with('status', __(':r now notifies: its incidents are in the next digest and seen by everyone with access.', ['r' => RuleSet::labels()[$rule]]));
    }

    public function backToShadow(Request $request, string $rule): RedirectResponse
    {
        $this->adminOnly($request);
        $this->ruleState($rule)->update(['notifying_since' => null, 'notifying_by' => null, 'shadow_started_at' => now()]);

        return back()->with('status', __(':r is back in shadow. The next evaluation hides its incidents from non-admins.', ['r' => RuleSet::labels()[$rule]]));
    }

    public function testDigest(Request $request): RedirectResponse
    {
        $this->adminOnly($request);
        $digest = Digest::build();
        Notification::route('mail', $request->user()->email)->notify(new ControlCentreDigestNotification($digest, test: true));
        DB::table('incident_digests')->insert(['sent_at' => now(), 'recipients' => 1, 'new_count' => $digest['new']->count(),
            'worsened_count' => $digest['worsened']->count(), 'incident_ids' => json_encode($digest['new']->concat($digest['worsened'])->pluck('id')->all()), 'is_test' => true]);

        return back()->with('status', __('Test digest sent to :e.', ['e' => $request->user()->email]));
    }

    private function adminOnly(Request $request): void
    {
        abort_unless($request->user()->hasRole('admin'), 403);
    }

    private function ruleState(string $rule): IncidentRule
    {
        abort_unless(array_key_exists($rule, RuleSet::labels()), 404);

        return IncidentRule::forKeys([$rule])[$rule];
    }
}
