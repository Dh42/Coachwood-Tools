<?php

namespace App\Console\Commands;

use App\Amazon\Backfill\HistoryGrabRunner;
use App\Amazon\Ingestion\IngestionPipeline;
use App\Amazon\Ingestion\Sources\DataKioskDaily;
use App\Amazon\Ingestion\Sources\WeeklyCosts;
use App\Amazon\Ingestion\Sources\WeeklyTraffic;
use App\Amazon\Ingestion\Window;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads the December 2024 history grab (saved on the server 2026-11-27,
 * docs/context.md) into the fact tables, through the ledger: daily sales,
 * weekly costs and weekly traffic. The other six files (orders, sourcing,
 * returns, vendor codes, province, city) have no Phase 1 table and stay on
 * disk for Phase 3. A file already loaded is skipped.
 */
class AmazonLoadHistoryGrabCommand extends Command
{
    private const FILES = [
        'daily.sales' => DataKioskDaily::class,
        'weekly.sales_costs' => WeeklyCosts::class,
        'weekly.traffic' => WeeklyTraffic::class,
    ];

    protected $signature = 'amazon:load-history-grab';

    protected $description = 'Loads the saved December 2024 Data Kiosk history into the fact tables';

    public function handle(IngestionPipeline $pipeline): int
    {
        $manifest = HistoryGrabRunner::manifest();
        if ($manifest === []) {
            $this->warn('No history grab manifest in storage/app/private/'.HistoryGrabRunner::MANIFEST.'.');

            return self::SUCCESS;
        }

        foreach (self::FILES as $key => $class) {
            $entry = $manifest[$key] ?? null;
            if (($entry['status'] ?? null) !== 'saved') {
                $this->warn("  {$key}: not saved in the grab; skipped.");

                continue;
            }
            $path = HistoryGrabRunner::path($key);
            if (DB::table('amazon_report_requests')->where('source_system', 'history_grab')->where('document_path', $path)->where('status', 'done')->exists()) {
                $this->line("  {$key}: already loaded.");

                continue;
            }

            $result = $pipeline->ingestFile(app($class), Window::of($entry['start'], $entry['end']), $path);
            $tally = array_count_values($result['periods']);
            ksort($tally);
            $this->line(sprintf('  %s: %d row(s); periods: %s', $key, $result['rows'], implode(', ', array_map(fn ($s, $n) => "{$n} {$s}", array_keys($tally), $tally))));
        }

        return self::SUCCESS;
    }
}
