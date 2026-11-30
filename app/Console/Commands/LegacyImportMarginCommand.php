<?php

namespace App\Console\Commands;

use App\Console\Concerns\StopsAfterCutover;
use App\Legacy\MarginImporter;
use Illuminate\Console\Command;

/**
 * Copies the margin tools' tables from the old app (MarginImporter).
 * Reads the old database through the read-only `legacy` connection and
 * prints counts only. Refuses once the margin group has moved.
 */
class LegacyImportMarginCommand extends Command
{
    use StopsAfterCutover;

    protected $signature = 'legacy:import-margin
        {--dry-run : Do the whole import, report it, then roll it back}';

    protected $description = 'Copy Net Realized Price rates and settings, Net PPM settings and cost scenarios, and Deal Funding asks from the old app, IDs preserved';

    public function handle(): int
    {
        if ($this->hasMovedFromOldApp('margin')) {
            return self::FAILURE;
        }

        return $this->report(MarginImporter::run(MarginImporter::TABLES, (bool) $this->option('dry-run')));
    }

    /** @param  array<string, array{read: int, new: int, updated: int, removed: int}>  $report */
    private function report(array $report): int
    {
        $this->table(['Table', 'Rows in old app', 'New here', 'Updated', 'Removed here'], collect($report)->map(
            fn (array $counts, string $table) => [$table, $counts['read'], $counts['new'], $counts['updated'], $counts['removed']],
        )->values()->all());
        $this->info($this->option('dry-run') ? 'Dry run: nothing was saved.' : 'Import complete.');

        return self::SUCCESS;
    }
}
