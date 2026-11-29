<?php

namespace App\Console\Commands;

use App\Legacy\AmazonDataComparison;
use Illuminate\Console\Command;

/**
 * The Phase 1 gate check (spec 13): does the Amazon data this app pulled
 * itself match the old app's within 0.5%? With --record (the daily
 * scheduled run) the result is stored, and Data Reliability counts the
 * passing days. Counts and percentages only.
 */
class CompareAmazonDataCommand extends Command
{
    protected $signature = 'compare:amazon-data
        {--weeks=8 : How far back to compare}
        {--record : Store today\'s result for the gate}';

    protected $description = 'Compares this app\'s Amazon facts with the old app\'s (Phase 1 gate)';

    public function handle(): int
    {
        $results = (new AmazonDataComparison(max(1, (int) $this->option('weeks'))))->run();

        $this->table(['Data', 'Matched rows', 'Within 0.5%', 'Outside', 'Largest gap', 'Only here', 'Only old', 'Result'], collect($results)->map(fn (array $r, string $family) => [
            $family, $r['matched'], $r['within'], $r['outside'],
            $r['max_diff_pct'] === null ? '—' : number_format($r['max_diff_pct'], 2).'%',
            $r['only_new'], $r['only_old'], $r['status'],
        ])->values()->all());

        foreach ($results as $family => $r) {
            if ($r['fields'] !== []) {
                $this->warn("{$family}: outside by field: ".collect($r['fields'])->map(fn ($n, $f) => "{$f} {$n}")->implode(', '));
                $this->line('  by period: '.collect($r['by_period'])->map(fn ($n, $p) => "{$p} {$n}")->implode(', '));
                $this->line('  which side: '.collect($r['by_side'])->map(fn ($n, $s) => "{$s} {$n}")->implode(', '));
                foreach ($r['examples'] as $example) {
                    $this->line('  '.$example);
                }
            }
            if ($r['only_old'] > 0) {
                $this->line("{$family}: {$r['only_old']} row(s) only in the old app, {$r['only_old_all_zero']} of them all zeros.");
            }
        }

        if ($this->option('record')) {
            AmazonDataComparison::record($results);
            $streaks = AmazonDataComparison::streaks();
            $this->info('Recorded. Passing days in a row: '.collect($streaks)->map(fn ($n, $f) => "{$f} {$n}")->implode(', ').'.');
        }

        return self::SUCCESS;
    }
}
