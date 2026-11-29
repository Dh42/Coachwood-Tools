<?php

use App\Scheduling\TaskRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 2 plan, step 2. The old app scans Amazon.ca until the end of Phase 3
 * (decision 2026-11-29), on even hours for up to 25 minutes, so the copy
 * runs hourly at :45. It refuses once the `pricing` group has moved. The
 * clean-up applies the retention rule (spec section 4, rule 2).
 */
return new class extends Migration
{
    public function up(): void
    {
        TaskRegistry::register([
            'command' => 'legacy:import-price-monitor',
            'name' => 'Pricing: copy the old app\'s price checks',
            'description' => 'Copies the old app\'s new Amazon.ca price checks, scan runs and alert settings. Switch it off when the pricing group moves (cutover:move pricing).',
            'cron_expression' => '45 * * * *',
        ]);
        TaskRegistry::register([
            'command' => 'pricing:prune',
            'name' => 'Pricing: clean-up',
            'description' => 'Deletes price observations older than three years and finished scans\' queue rows, in small batches.',
            'cron_expression' => '25 3 * * *',
        ]);
    }

    public function down(): void
    {
        TaskRegistry::unregister('legacy:import-price-monitor');
        TaskRegistry::unregister('pricing:prune');
    }
};
