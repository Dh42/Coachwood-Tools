<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4, batch 1: the Control Centre and its tasks.
 *
 * - incidents:evaluate reads this app's data only, so it starts on, every
 *   rule in shadow. Daily 11:40 UTC, after the forecast runs.
 * - incidents:digest is on, but sends nothing until an admin switches a rule
 *   to notifying (docs/phase-4-plan.md, assumption 6). 07:30 Toronto.
 * - control-centre:summarize calls the Anthropic API, so it starts off: the
 *   old app's vc-birdseye:summarize still runs until the control-centre
 *   group moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('exception_params')->count() === 0) {
            DB::table('exception_params')->insert([
                'reason' => 'Initial parameters: the spec 11.1 and 11.3 starting values',
                'effective_from' => '2020-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        ToolRegistry::register([
            'slug' => 'control-centre',
            'name' => 'Control Centre',
            'description' => 'Problems across the Amazon tools ranked by the money and time at stake, each with its evidence, and every product\'s full picture (the old VC Birdseye).',
            'group' => 'Amazon',
            'icon' => 'alert',
            'url' => '/tools/control-centre',
        ]);

        TaskRegistry::register([
            'command' => 'incidents:evaluate',
            'name' => 'Control Centre: evaluate rules',
            'description' => 'Runs the exception rules on this app\'s data and updates the Control Centre\'s incidents.',
            'cron_expression' => '40 11 * * *',
        ]);
        TaskRegistry::register([
            'command' => 'incidents:digest',
            'name' => 'Control Centre: daily digest',
            'description' => 'Emails admins the new and worsened incidents from rules that notify. Sends nothing while every rule is in shadow.',
            'cron_expression' => '30 7 * * *',
            'timezone' => 'America/Toronto',
        ]);
        TaskRegistry::register([
            'command' => 'control-centre:summarize',
            'name' => 'Control Centre: AI summaries',
            'description' => 'Writes the short AI summary on each product card (Anthropic API). Switch on after the old app\'s vc-birdseye:summarize is off.',
            'cron_expression' => '15 5 * * *',
            'enabled' => false,
        ]);
    }

    public function down(): void
    {
        foreach (['control-centre:summarize', 'incidents:digest', 'incidents:evaluate'] as $command) {
            TaskRegistry::unregister($command);
        }
        ToolRegistry::unregister('control-centre');
    }
};
