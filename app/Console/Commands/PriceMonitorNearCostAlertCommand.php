<?php

namespace App\Console\Commands;

use App\Models\PriceMonitorAlertRecipient;
use App\Models\PriceMonitorAlertSetting;
use App\Notifications\PriceMonitorNearCostAlertNotification;
use App\Services\PriceMonitor\AlertMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Deliberately separate from price-monitor:scan itself (which runs every 2
 * hours as a resume mechanism, not a fixed once-daily clock) — this is
 * scheduled well after the scan is expected to be done for the day, so it
 * reports on a settled run rather than racing it. The send time itself is
 * admin-editable from Price Monitor > Alert Settings, which just updates
 * this task's own scheduled_tasks row (cron_expression/timezone) — same
 * mechanism as Admin > Scheduler, wrapped in a plain time picker.
 *
 * Recipients and which Categorizer categories trigger a mention are both
 * admin-editable at Price Monitor > Alert Settings (PriceMonitorAlertRecipient
 * / PriceMonitorAlertSetting) rather than hardcoded — this command just reads
 * whatever's currently configured. Matching logic lives in AlertMatcher,
 * shared with the Alert Settings page's "Send Test" action so a test send
 * previews exactly what a real run would produce.
 */
class PriceMonitorNearCostAlertCommand extends Command
{
    protected $signature = 'price-monitor:near-cost-alert';

    protected $description = 'Emails the configured recipients every product in the configured alert categories from the most recently completed scan.';

    public function handle(): int
    {
        $run = AlertMatcher::latestCompletedRun();

        if (! $run) {
            $this->info('No completed scan run found — nothing to report.');

            return self::SUCCESS;
        }

        $recipients = PriceMonitorAlertRecipient::orderBy('email')->pluck('email')->all();
        if (empty($recipients)) {
            $this->info('No alert recipients configured — nothing to send.');

            return self::SUCCESS;
        }

        $categories = PriceMonitorAlertSetting::current()->categories ?? [];
        if (empty($categories)) {
            $this->info('No alert categories configured — nothing to send.');

            return self::SUCCESS;
        }

        $grouped = AlertMatcher::matchedProductsByCategory($run, $categories);

        if (empty($grouped)) {
            $this->info("No products matched the configured alert categories in run #{$run->id} ({$run->run_date->toDateString()}) — nothing to report.");

            return self::SUCCESS;
        }

        Notification::route('mail', $recipients)
            ->notify(new PriceMonitorNearCostAlertNotification($run, $grouped));

        $count = collect($grouped)->sum(fn ($rows) => count($rows));
        $this->info("Sent price alert for {$count} product-category match(es) from run #{$run->id}.");

        return self::SUCCESS;
    }
}
