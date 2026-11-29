<?php

namespace App\Console\Commands;

use App\Console\Concerns\StopsAfterCutover;
use App\Legacy\PriceMonitorImporter;
use Illuminate\Console\Command;

/**
 * Runs hourly on the server while the old app scans Amazon.ca (Phase 2 plan,
 * step 2), and in `legacy:sync`. It reads the old database through the
 * read-only `legacy` connection and prints counts only.
 */
class LegacyImportPriceMonitorCommand extends Command
{
    use StopsAfterCutover;

    protected $signature = 'legacy:import-price-monitor
        {--full : Read every old price check again, not only the new ones}
        {--dry-run : Do the whole import, report it, then roll it back}';

    protected $description = 'Copy the Amazon.ca Price Monitor\'s scans, price checks and alert settings from the old app (safe to re-run)';

    public function handle(): int
    {
        if ($this->hasMovedFromOldApp('pricing')) {
            return self::FAILURE;
        }

        $report = PriceMonitorImporter::make()->run((bool) $this->option('dry-run'), (bool) $this->option('full'));

        $this->table(['Table', 'Rows read from old app', 'New here', 'Updated', 'Removed here'], collect($report)->map(
            fn (array $counts, string $table) => [$table, $counts['read'], $counts['new'], $counts['updated'], $counts['removed']],
        )->values()->all());

        $this->info($this->option('dry-run') ? 'Dry run: nothing was saved.' : 'Import complete.');

        return self::SUCCESS;
    }
}
