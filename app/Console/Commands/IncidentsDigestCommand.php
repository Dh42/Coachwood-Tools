<?php

namespace App\Console\Commands;

use App\Incidents\Digest;
use App\Notifications\ControlCentreDigestNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Emails the daily Control Centre digest to admins (decision 2026-12-01).
 * Only incidents from rules an admin has switched to notifying are in it,
 * so nothing is sent while every rule is in shadow.
 */
class IncidentsDigestCommand extends Command
{
    protected $signature = 'incidents:digest';

    protected $description = 'Emails new and worsened Control Centre incidents to admins';

    public function handle(): int
    {
        $digest = Digest::build();
        $count = $digest['new']->count() + $digest['worsened']->count();
        if ($count === 0) {
            $this->info('Nothing new or worse from a notifying rule. No email sent.');

            return self::SUCCESS;
        }
        $to = Digest::recipients();
        if ($to === []) {
            $this->warn('No recipients: set CONTROL_CENTRE_DIGEST_TO, or there are no active admins.');

            return self::SUCCESS;
        }

        Notification::route('mail', $to)->notify(new ControlCentreDigestNotification($digest));
        $all = $digest['new']->concat($digest['worsened']);
        Digest::markSent($all);
        DB::table('incident_digests')->insert(['sent_at' => now(), 'recipients' => count($to), 'new_count' => $digest['new']->count(),
            'worsened_count' => $digest['worsened']->count(), 'incident_ids' => json_encode($all->pluck('id')->all()), 'is_test' => false]);
        $this->info(sprintf('Digest sent to %d recipient(s): %d new, %d worsened.', count($to), $digest['new']->count(), $digest['worsened']->count()));

        return self::SUCCESS;
    }
}
