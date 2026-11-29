<?php

namespace App\Console\Commands;

use App\Cutover\Cutover;
use App\Services\PriceMonitor\MrpCogsImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-time load of our real COGS into products.cogs from the MRP workbook.
 * A command reading the file rather than a data migration, so actual cost
 * figures never land in git — copy the workbook to the server, run this,
 * delete the copy. Products the workbook doesn't cover are left untouched.
 */
class ProductsImportMrpCogsCommand extends Command
{
    protected $signature = 'products:import-mrp-cogs {file : Path to the "Mix - MRP.xlsx" workbook} {--dry-run : Show what would change without saving}';

    protected $description = 'Loads our actual per-unit COGS (CAD) into products.cogs from the MRP workbook\'s FG Pipeline sheet';

    public function handle(MrpCogsImporter $importer): int
    {
        // Until the products group moves, the old app's list is copied over this one every night (decision 2026-11-29).
        if (! $this->option('dry-run') && ! Cutover::hasMoved('products')) {
            $this->error('Products are still copied from the old app, so this would be overwritten tonight. Run it in the old app, or after `cutover:move products`.');

            return self::FAILURE;
        }

        $path = $this->argument('file');
        if (! is_file($path)) {
            $this->error("No file at {$path}");

            return self::FAILURE;
        }

        $parsed = $importer->parse($path);
        $result = $importer->match($parsed['by_sku']);
        $this->info(count($parsed['by_sku'])." FG SKUs with a cost; USD to CAD at the sheet's rate ({$parsed['rate']}).");

        $this->table(['ASIN', 'FG SKU', 'Old COGS', 'New COGS', 'Title'], array_map(fn ($m) => [
            $m['product']->asin, $m['fg_sku'],
            $m['old'] === null ? '—' : number_format($m['old'], 2), number_format($m['new'], 2),
            mb_strimwidth((string) $m['product']->title, 0, 50, '…'),
        ], $result['matched']));
        $this->info(count($result['matched']).' product(s) matched, '.count($result['unmatched']).' with no row in the workbook (left unchanged).');

        if ($this->option('dry-run')) {
            $this->warn('Dry run — nothing saved.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($result) {
            foreach ($result['matched'] as $m) {
                $m['product']->update(['cogs' => $m['new']]);
            }
        });
        $this->info('Saved.');

        return self::SUCCESS;
    }
}
