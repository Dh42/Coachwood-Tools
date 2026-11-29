<?php

namespace App\Console\Commands;

use App\Legacy\AmazonDataImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Copies the old app's Amazon data into the Phase 1 fact tables
 * (AmazonDataImporter). Reads the old database through the read-only
 * `legacy` connection and prints counts only.
 */
class LegacyImportAmazonDataCommand extends Command
{
    protected $signature = 'legacy:import-amazon-data
        {--dry-run : Do the whole import, report it, then roll it back}';

    protected $description = 'Copy the old app\'s Amazon sales reports, weekly metrics, forecast snapshots and PO lines into the Phase 1 fact tables';

    public function handle(AmazonDataImporter $importer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        DB::beginTransaction();
        try {
            $report = $importer->run();
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->table(['Old table', 'Rows read', 'Written', 'Skipped', 'Periods'], collect($report)->map(
            fn (array $c, string $table) => [$table, $c['read'], $c['written'], $c['skipped'], $c['periods']],
        )->values()->all());
        $this->line('Skipped: a week this app already pulled itself, a week not starting on a Sunday, or a row already copied.');
        $this->info($dryRun ? 'Dry run: nothing was saved.' : 'Import complete.');

        return self::SUCCESS;
    }
}
