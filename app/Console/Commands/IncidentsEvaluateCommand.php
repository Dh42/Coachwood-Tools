<?php

namespace App\Console\Commands;

use App\Incidents\Engine;
use App\Incidents\RuleSet;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Runs every exception rule and updates the incidents (spec 11; Phase 4, batch 1). Reads this app's data only. */
class IncidentsEvaluateCommand extends Command
{
    protected $signature = 'incidents:evaluate {--date= : Evaluate as of this date (YYYY-MM-DD), for checking}';

    protected $description = 'Runs the exception rules and updates the Control Centre\'s incidents';

    public function handle(Engine $engine): int
    {
        $today = $this->option('date') ? CarbonImmutable::parse((string) $this->option('date')) : null;
        $started = microtime(true);
        $result = $engine->run($today);
        $labels = RuleSet::labels();

        $this->table(['Rule', 'Status', 'Signals', 'Note'], collect($result['rules'])->map(fn ($r, $key) => [$labels[$key] ?? $key, $r['status'], $r['signals'], $r['message'] ?? ''])->values()->all());
        $this->info(sprintf('%d incident(s) opened, %d resolved automatically, %d unresolved. %.1f s, peak memory %d MB.',
            $result['opened'], $result['resolved'], $result['unresolved'], microtime(true) - $started, memory_get_peak_usage(true) / 1048576));

        return collect($result['rules'])->contains(fn ($r) => $r['status'] === 'failed') ? self::FAILURE : self::SUCCESS;
    }
}
