<?php

namespace App\Incidents;

use App\Models\ExceptionParams;
use App\Models\Incident;
use App\Models\IncidentRule;
use App\Models\IncidentSignal;
use App\Services\Nrp\NrpService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns the rules' signals into incidents (spec 11.2; docs/phase-4-plan.md):
 *
 * 1. A signal joins its ASIN's (or feed's) unresolved incident if that
 *    incident was last seen within group_window_days; otherwise it opens one.
 * 2. An incident's three money figures are each the largest of its open
 *    signals', never a sum, and are never added to each other.
 * 3. A signal a rule didn't find again is cleared. An incident with every
 *    signal cleared for clear_after_days is resolved automatically.
 * 4. A rule that needs sales doesn't run while the last week of daily sales
 *    isn't complete in the ledger, and its signals are left as they were.
 * 5. An incident is in shadow (admins only, not in the digest) until one of
 *    its open signals comes from a rule that notifies.
 */
class Engine
{
    public function __construct(private readonly NrpService $nrp, private readonly Ranking $ranking) {}

    /**
     * @return array{rules: array<string, array{status: string, signals: int, message: ?string}>, opened: int, resolved: int, unresolved: int}
     */
    public function run(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $params = ExceptionParams::current();
        $rules = RuleSet::all();
        $states = IncidentRule::forKeys(array_keys($rules));
        $context = new Context($today, $params, $this->nrp);
        $now = now();

        $report = [];
        $found = [];
        foreach ($rules as $key => $rule) {
            if (! $states[$key]->enabled) {
                $report[$key] = ['status' => 'disabled', 'signals' => 0, 'message' => null];

                continue;
            }
            if ($rule->needsCompleteSales() && ! $context->salesComplete()) {
                $days = array_keys($context->salesBlocking());
                $report[$key] = ['status' => 'held', 'signals' => 0, 'message' => 'Daily sales not complete for '.implode(', ', $days).'; signals kept as they were.'];

                continue;
            }
            try {
                $found[$key] = $rule->evaluate($context);
                $report[$key] = ['status' => 'ok', 'signals' => count($found[$key]), 'message' => null];
            } catch (Throwable $e) {
                Log::error('Exception rule failed', ['rule' => $key, 'error' => $e->getMessage()]);
                $report[$key] = ['status' => 'failed', 'signals' => 0, 'message' => $e->getMessage()];
            }
        }

        $opened = 0;
        $resolved = 0;
        DB::transaction(function () use ($found, $rules, $states, $params, $context, $today, $now, &$opened, &$resolved) {
            $families = $context->families();
            $seen = [];
            foreach ($found as $key => $signals) {
                foreach ($signals as $signal) {
                    $incident = Incident::unresolved()->where('subject_key', $signal->subjectKey())
                        ->whereDate('window_end', '>=', $today->subDays($params->group_window_days)->toDateString())->orderByDesc('id')->first();
                    if ($incident === null) {
                        $product = $signal->asin !== null ? $context->product($signal->asin) : null;
                        $incident = Incident::create([
                            'product_id' => $product?->id, 'asin' => $signal->asin, 'family_id' => $signal->asin !== null ? ($families[$signal->asin] ?? null) : null,
                            'subject_key' => $signal->subjectKey(), 'window_start' => $today->toDateString(), 'window_end' => $today->toDateString(),
                            'primary_type' => $signal->type, 'status' => 'open', 'rule_version' => $rules[$key]->version(), 'params_id' => $params->id,
                            'in_shadow' => true, 'opened_at' => $now,
                        ]);
                        $opened++;
                    } elseif ($incident->window_end->lt($today)) {
                        $incident->update(['window_end' => $today->toDateString()]);
                    }
                    $values = [
                        'signal_type' => $signal->type, 'rule_version' => $rules[$key]->version(), 'summary' => mb_substr($signal->summary, 0, 500),
                        'last_seen_at' => $now, 'cleared_at' => null, 'realized_loss' => $signal->realizedLoss, 'weighted_exposure' => $signal->weightedExposure,
                        'gross_at_risk' => $signal->grossAtRisk, 'urgency' => $signal->urgency, 'quality' => $signal->quality,
                        'irreversibility' => $signal->irreversibility, 'evidence_json' => $signal->evidence, 'source_table' => $signal->sourceTable, 'source_id' => $signal->sourceId,
                    ];
                    $row = IncidentSignal::where('incident_id', $incident->id)->where('signal_key', $signal->key)->first();
                    $row === null
                        ? IncidentSignal::create($values + ['incident_id' => $incident->id, 'signal_key' => $signal->key, 'detected_at' => $now])
                        : $row->update($values);
                    $seen[$incident->id][$signal->key] = true;
                }
            }

            // Signals of rules that ran but didn't find them again.
            $ran = array_keys($found);
            $stale = IncidentSignal::whereIn('signal_type', $ran)->whereNull('cleared_at')
                ->whereHas('incident', fn ($q) => $q->unresolved())->get();
            foreach ($stale as $signal) {
                if (! isset($seen[$signal->incident_id][$signal->signal_key])) {
                    $signal->update(['cleared_at' => $now]);
                }
            }

            $notifying = collect($states)->filter(fn (IncidentRule $r) => $r->isNotifying())->keys()->all();
            foreach (Incident::unresolved()->with('signals')->get() as $incident) {
                $resolved += $this->refresh($incident, $notifying, $params, $now) ? 1 : 0;
            }
            $this->ranking->rank($params);
        });

        return ['rules' => $report, 'opened' => $opened, 'resolved' => $resolved, 'unresolved' => Incident::unresolved()->count()];
    }

    /** Recomputes an incident's figures and state from its signals. Returns true when it resolved itself. */
    private function refresh(Incident $incident, array $notifying, ExceptionParams $params, $now): bool
    {
        $open = $incident->signals->whereNull('cleared_at');
        $basis = $open->isNotEmpty() ? $open : $incident->signals;
        $primary = $basis->sortByDesc(fn ($s) => [$s->weighted_exposure ?? -1, $s->gross_at_risk ?? -1, $s->urgency])->first();
        $max = fn (string $col) => $basis->pluck($col)->filter(fn ($v) => $v !== null)->max();

        $clearSince = $open->isEmpty() ? ($incident->all_clear_since ?? $now) : null;
        $changes = [
            'realized_loss' => $max('realized_loss'), 'weighted_exposure' => $max('weighted_exposure'), 'gross_at_risk' => $max('gross_at_risk'),
            'primary_type' => $primary?->signal_type ?? $incident->primary_type, 'rule_version' => $primary?->rule_version ?? $incident->rule_version,
            'in_shadow' => $open->pluck('signal_type')->intersect($notifying)->isEmpty(),
            'all_clear_since' => $clearSince,
        ];
        if ($clearSince !== null && $clearSince->lte($now->copy()->subDays($params->clear_after_days))) {
            $changes += ['status' => 'resolved', 'resolved_at' => $now, 'resolved_by' => null,
                'resolution_note' => "Resolved automatically: no rule found it for {$params->clear_after_days} days."];
        }
        $incident->update($changes);

        return isset($changes['status']);
    }
}
