<?php

namespace App\Console\Commands;

use App\Console\Concerns\StopsAfterCutover;
use App\Legacy\MarginImporter;
use Illuminate\Console\Command;

/**
 * Copies the old Marketplace Forecast's cost-change log, which the Net PPM
 * watchlist reads. Runs until the forecast group (Marketplace Forecast,
 * Phase 3 batch 4) moves, whether or not the margin tools have. Counts only.
 */
class LegacyImportCostChangesCommand extends Command
{
    use StopsAfterCutover;

    protected $signature = 'legacy:import-cost-changes
        {--dry-run : Do the whole import, report it, then roll it back}';

    protected $description = 'Copy the old Marketplace Forecast\'s cost-change log from the old app, IDs preserved';

    public function handle(): int
    {
        if ($this->hasMovedFromOldApp('forecast')) {
            return self::FAILURE;
        }

        $report = MarginImporter::run(MarginImporter::COST_CHANGES, (bool) $this->option('dry-run'));

        $this->table(['Table', 'Rows in old app', 'New here', 'Updated', 'Removed here'], collect($report)->map(
            fn (array $counts, string $table) => [$table, $counts['read'], $counts['new'], $counts['updated'], $counts['removed']],
        )->values()->all());
        $this->info($this->option('dry-run') ? 'Dry run: nothing was saved.' : 'Import complete.');

        return self::SUCCESS;
    }
}
