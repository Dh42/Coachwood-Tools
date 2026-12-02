<?php

namespace App\Incidents;

use App\Models\ExceptionParams;
use App\Models\Incident;

/**
 * Ranks unresolved incidents (spec 11.3):
 * R = w_E × E + w_U × U + w_Q × Q + w_I × I, each 0 to 1.
 *
 * - E: the percentile of the incident's weighted exposure among unresolved
 *   incidents that have one; 0 without one.
 * - U, I: the highest urgency and irreversibility of its open signals.
 * - Q: the evidence quality of its primary signal (the one with the largest
 *   exposure).
 *
 * Each rule sets U, Q and I on its signals, with the reasons in its class.
 */
class Ranking
{
    public function rank(ExceptionParams $p): void
    {
        $incidents = Incident::unresolved()->with('signals')->get();
        $values = $incidents->pluck('weighted_exposure')->filter(fn ($v) => $v !== null)->sort()->values();
        $m = $values->count();

        foreach ($incidents as $incident) {
            $open = $incident->signals->whereNull('cleared_at');
            $basis = $open->isNotEmpty() ? $open : $incident->signals;
            $e = $incident->weighted_exposure === null || $m === 0 ? 0.0
                : $values->filter(fn ($v) => $v <= $incident->weighted_exposure)->count() / $m;
            $primary = $basis->sortByDesc(fn ($s) => [$s->weighted_exposure ?? -1, $s->gross_at_risk ?? -1, $s->urgency])->first();
            $score = $p->weight_exposure * $e
                + $p->weight_urgency * (float) $basis->max('urgency')
                + $p->weight_quality * (float) ($primary?->quality ?? 0)
                + $p->weight_irreversibility * (float) $basis->max('irreversibility');
            $incident->update(['rank_score' => round($score, 4)]);
        }
    }
}
