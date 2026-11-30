<?php

namespace App\Console\Commands;

use App\Console\Concerns\StopsAfterCutover;
use App\Legacy\ForecastImporter;
use Illuminate\Console\Command;

/**
 * Copies the forecast tools' tables from the old app (ForecastImporter).
 * Reads the old database through the read-only `legacy` connection and
 * prints counts only. Refuses once the forecast group has moved.
 */
class LegacyImportForecastCommand extends Command
{
    use StopsAfterCutover;

    protected $signature = 'legacy:import-forecast
        {--dry-run : Do the whole import, report it, then roll it back}';

    protected $description = 'Copy PO Forecasting\'s, Marketplace Forecast\'s and Stock Forecast\'s settings and runs from the old app, IDs preserved';

    public function handle(): int
    {
        if ($this->hasMovedFromOldApp('forecast')) {
            return self::FAILURE;
        }

        $report = ForecastImporter::run((bool) $this->option('dry-run'));
        $this->table(['Table', 'Rows in old app', 'New here', 'Updated', 'Removed here'], collect($report)->map(
            fn (array $counts, string $table) => [$table, $counts['read'], $counts['new'], $counts['updated'], $counts['removed']],
        )->values()->all());
        $this->info($this->option('dry-run') ? 'Dry run: nothing was saved.' : 'Import complete.');

        return self::SUCCESS;
    }
}
