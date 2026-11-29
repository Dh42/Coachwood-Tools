<?php

namespace App\Console\Commands;

use App\Pricing\Alerts\EventAlerts;
use App\Pricing\Events\PriceEventSync;
use Illuminate\Console\Command;

/**
 * Finds price events in the observations (Phase 2 plan, step 4) and emails
 * what changed (step 7, EventAlerts). Runs hourly after the copy of the old
 * app's scans; --all replays every product, which is how a threshold change
 * is applied and how the history is replayed for the gate. A replay sends
 * nothing.
 */
class PricingEventsCommand extends Command
{
    protected $signature = 'pricing:events
        {--all : Replay every product\'s history, not only products with new observations}
        {--no-alerts : Don\'t send the change alert}';

    protected $description = 'Finds sustained Amazon.ca price drops (price events) in the price observations';

    public function handle(PriceEventSync $sync): int
    {
        $result = $sync->run((bool) $this->option('all'));
        $counts = collect($result['changes'])->countBy('type');

        $this->info(sprintf('Replayed %d product(s): %d event(s). Opened %d, deepened %d, closed %d.',
            $result['products'], $result['events'], $counts['opened'] ?? 0, $counts['deepened'] ?? 0, $counts['closed'] ?? 0));

        // A replay of the history never emails (EventAlerts only sends the last 48 hours anyway).
        if (! $this->option('all') && ! $this->option('no-alerts')) {
            $sent = EventAlerts::send($result['changes']);
            $this->line($sent > 0 ? "Emailed {$sent} change(s)." : 'No change to email.');
        }

        return self::SUCCESS;
    }
}
