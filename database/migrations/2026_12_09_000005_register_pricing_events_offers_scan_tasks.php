<?php

use App\Scheduling\TaskRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 2 plan, steps 4, 5, 7 and 8 (decision 2026-11-29: built in one pass).
 *
 * On now:
 * - pricing:events, hourly after the copy of the old app's scans (:45), with
 *   the change alert
 * - pricing:offers-scan, tier A daily and every product twice a week. It reads
 *   the offers API and loads no Amazon.ca page, so it isn't held back by the
 *   one-scraper rule
 * - pricing:digest, daily after the old app's 07:00 alert
 * Off until the pricing group moves (only one app may scan Amazon.ca):
 * - pricing:scan tier A (hourly, a new run every 4 hours) and tier B (every
 *   2 hours, to resume the day's run)
 */
return new class extends Migration
{
    private const TASKS = [
        ['command' => 'pricing:events', 'name' => 'Pricing: price events and change alert', 'description' => 'Finds sustained Amazon.ca price drops in new prices and emails alert-level changes (shadow: admins only, or PRICING_ALERTS_TO).', 'cron_expression' => '50 * * * *'],
        ['command' => 'pricing:offers-scan --tier=A', 'name' => 'Pricing: offers on top listings', 'description' => 'Reads every offer (seller ID, price, buy box) on the top products\' Amazon.ca listings from the offers API. Daily.', 'cron_expression' => '10 9 * * *'],
        ['command' => 'pricing:offers-scan --tier=all', 'name' => 'Pricing: offers on every listing', 'description' => 'Reads every offer on every active product\'s Amazon.ca listing from the offers API. Mondays and Thursdays.', 'cron_expression' => '30 9 * * 1,4'],
        ['command' => 'pricing:digest', 'name' => 'Pricing: daily digest', 'description' => 'Emails the open price drops and how long each product has been in each category (shadow: admins only, or PRICING_ALERTS_TO).', 'cron_expression' => '30 7 * * *', 'timezone' => 'America/Toronto'],
        ['command' => 'pricing:scan --tier=A', 'name' => 'Pricing: scan tier A', 'description' => 'Scans the top products in Ontario, a new run every 4 hours. Off until the pricing group moves: the old app scans until then.', 'cron_expression' => '5 * * * *', 'enabled' => false],
        ['command' => 'pricing:scan --tier=B', 'name' => 'Pricing: scan tier B', 'description' => 'Scans every active product in every province once a day; runs every 2 hours to resume. Off until the pricing group moves.', 'cron_expression' => '35 */2 * * *', 'enabled' => false],
    ];

    public function up(): void
    {
        foreach (self::TASKS as $task) {
            TaskRegistry::register($task);
        }
    }

    public function down(): void
    {
        foreach (self::TASKS as $task) {
            TaskRegistry::unregister($task['command']);
        }
    }
};
