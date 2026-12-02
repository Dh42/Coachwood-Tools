<?php

namespace App\Incidents;

use App\Models\ExceptionParams;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The daily Control Centre digest (spec 11.4; decision 2026-12-01): new and
 * worsened incidents from rules that notify, top ranked first. Worsened: the
 * weighted exposure has grown by worsened_pct since it was last emailed, or
 * a rule has joined it.
 */
final class Digest
{
    /** @return array{new: Collection<int, Incident>, worsened: Collection<int, Incident>} */
    public static function build(): array
    {
        $p = ExceptionParams::current();
        $incidents = Incident::unresolved()->where('in_shadow', false)->with(['signals', 'product'])->orderByDesc('rank_score')->orderBy('id')->get();
        $new = collect();
        $worsened = collect();
        foreach ($incidents as $incident) {
            if ($incident->notified_at === null) {
                $new->push($incident);

                continue;
            }
            $types = $incident->signals->whereNull('cleared_at')->pluck('signal_type')->unique();
            $before = array_filter(explode(',', (string) $incident->notified_types));
            $grew = $incident->weighted_exposure !== null && $incident->notified_exposure !== null
                && $incident->weighted_exposure >= $incident->notified_exposure * (1 + $p->worsened_pct / 100);
            $gained = $types->diff($before)->isNotEmpty();
            if ($grew || $gained || ($incident->notified_exposure === null && $incident->weighted_exposure !== null)) {
                $worsened->push($incident);
            }
        }

        return ['new' => $new, 'worsened' => $worsened];
    }

    /** Records what each incident looked like when it was emailed. */
    public static function markSent(Collection $incidents): void
    {
        foreach ($incidents as $incident) {
            $incident->update([
                'notified_at' => now(), 'notified_exposure' => $incident->weighted_exposure,
                'notified_types' => $incident->signals->whereNull('cleared_at')->pluck('signal_type')->unique()->implode(','),
            ]);
        }
    }

    /** @return list<string> CONTROL_CENTRE_DIGEST_TO if set, otherwise every active admin (decision 2026-12-01). */
    public static function recipients(): array
    {
        $configured = array_values(array_filter(array_map('trim', explode(',', (string) config('control_centre.digest_to')))));

        return $configured !== [] ? $configured : User::role('admin')->whereNull('disabled_at')->orderBy('email')->pluck('email')->all();
    }
}
