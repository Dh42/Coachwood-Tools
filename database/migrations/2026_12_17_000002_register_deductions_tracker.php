<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 4, batch 2: the Deductions Tracker and its two pulls. Both only read
 * from Amazon and the old app has neither, so they start on.
 *
 * - promotions:pull at 08:00 UTC, before forecast:sync-demand-events (11:05)
 *   turns the promotions into demand events.
 * - deductions:pull at 08:40 UTC, before incidents:evaluate (11:40).
 */
return new class extends Migration
{
    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'deductions-tracker',
            'name' => 'Deductions Tracker',
            'description' => 'What Amazon actually paid and deducted, by month and category, against Net Realized Price\'s rate boxes, with each deduction\'s dispute status.',
            'group' => 'Amazon',
            'icon' => 'receipt',
            'url' => '/tools/deductions-tracker',
        ]);

        TaskRegistry::register([
            'command' => 'deductions:pull',
            'name' => 'Deductions: pull Amazon remittances',
            'description' => 'Reads the last 60 days of Amazon payments and their line items (Finance Remittance API) and categorises each line.',
            'cron_expression' => '40 8 * * *',
        ]);
        TaskRegistry::register([
            'command' => 'promotions:pull',
            'name' => 'Promotions: pull promotion and coupon results',
            'description' => 'Reads Amazon\'s promotion and coupon performance reports for promotions that started in the last 60 days.',
            'cron_expression' => '0 8 * * *',
        ]);
    }

    public function down(): void
    {
        foreach (['promotions:pull', 'deductions:pull'] as $command) {
            TaskRegistry::unregister($command);
        }
        ToolRegistry::unregister('deductions-tracker');
    }
};
