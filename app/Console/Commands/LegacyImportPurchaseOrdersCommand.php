<?php

namespace App\Console\Commands;

use App\Console\Concerns\StopsAfterCutover;
use App\Legacy\PurchaseOrdersImporter;
use Illuminate\Console\Command;

/**
 * Copies the PO tools' tables from the old app (PurchaseOrdersImporter).
 * Reads the old database through the read-only `legacy` connection and
 * prints counts only. Refuses once the purchase-orders group has moved.
 */
class LegacyImportPurchaseOrdersCommand extends Command
{
    use StopsAfterCutover;

    protected $signature = 'legacy:import-purchase-orders
        {--dry-run : Do the whole import, report it, then roll it back}';

    protected $description = 'Copy PO Checker uploads, PO overrides, classification settings, holidays and warehouses from the old app, IDs preserved';

    public function handle(): int
    {
        if ($this->hasMovedFromOldApp('purchase-orders')) {
            return self::FAILURE;
        }

        $report = PurchaseOrdersImporter::run((bool) $this->option('dry-run'));

        $this->table(['Table', 'Rows in old app', 'New here', 'Updated', 'Removed here'], collect($report)->map(
            fn (array $counts, string $table) => [$table, $counts['read'], $counts['new'], $counts['updated'], $counts['removed']],
        )->values()->all());
        $this->info($this->option('dry-run') ? 'Dry run: nothing was saved.' : 'Import complete.');

        return self::SUCCESS;
    }
}
