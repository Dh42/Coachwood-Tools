<?php

namespace App\Console\Commands;

use App\Console\Concerns\StopsAfterCutover;
use App\Legacy\GeoSalesImporter;
use Illuminate\Console\Command;

/**
 * Copies Geo Sales Intelligence's tables from the old app (GeoSalesImporter).
 * Reads the old database through the read-only `legacy` connection and
 * prints counts only. Refuses once the sales group has moved.
 */
class LegacyImportGeoSalesCommand extends Command
{
    use StopsAfterCutover;

    protected $signature = 'legacy:import-geo-sales
        {--dry-run : Do the whole import, report it, then roll it back}';

    protected $description = 'Copy Geo Sales Intelligence regional sales, lookups and seasonality from the old app, IDs preserved';

    public function handle(): int
    {
        if ($this->hasMovedFromOldApp('sales')) {
            return self::FAILURE;
        }

        $report = GeoSalesImporter::run((bool) $this->option('dry-run'));

        $this->table(['Table', 'Rows read from old app', 'New here', 'Updated', 'Removed here'], collect($report)->map(
            fn (array $counts, string $table) => [$table, $counts['read'], $counts['new'], $counts['updated'], $counts['removed']],
        )->values()->all());
        $this->info($this->option('dry-run') ? 'Dry run: nothing was saved.' : 'Import complete.');

        return self::SUCCESS;
    }
}
