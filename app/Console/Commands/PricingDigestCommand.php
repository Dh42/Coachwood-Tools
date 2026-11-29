<?php

namespace App\Console\Commands;

use App\Notifications\PriceDigestNotification;
use App\Pricing\Alerts\Digest;
use App\Pricing\Alerts\Recipients;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/** Emails the daily price digest (Phase 2 plan, step 7) to the alert recipients (admins in shadow). */
class PricingDigestCommand extends Command
{
    protected $signature = 'pricing:digest';

    protected $description = 'Emails the daily Amazon.ca price digest: open price drops and how long each product has been in each category';

    public function handle(): int
    {
        $to = Recipients::emails();
        if ($to === []) {
            $this->warn('No recipients: set PRICING_ALERTS_TO, or there are no active admins.');

            return self::SUCCESS;
        }

        $digest = Digest::build();
        Notification::route('mail', $to)->notify(new PriceDigestNotification($digest));
        $this->info(sprintf('Digest sent to %d recipient(s): %d open drop(s), %d categories.', count($to), count($digest['open']), count($digest['states'])));

        return self::SUCCESS;
    }
}
