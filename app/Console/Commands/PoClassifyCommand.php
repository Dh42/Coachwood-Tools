<?php

namespace App\Console\Commands;

use App\Services\PurchaseOrders\PoClassificationService;
use Illuminate\Console\Command;

/**
 * Cron entrypoint for PoClassificationService::run() — pure arithmetic over
 * PO lines, no API calls, cheap enough to run daily right after
 * po:snapshot (classification reads whatever po:snapshot just wrote, so
 * order matters — confirmed live in the legacy system).
 */
class PoClassifyCommand extends Command
{
    protected $signature = 'po:classify';

    protected $description = 'Runs the deterministic PO-line classifier against the current PO lines (amazon_po_lines)';

    public function handle(PoClassificationService $service): int
    {
        $counts = $service->run();

        $this->info(sprintf(
            'Classified %d line(s): %d bulk_buy, %d algorithmic, %d review_queue.',
            array_sum($counts), $counts['bulk_buy'], $counts['algorithmic'], $counts['review_queue']
        ));

        return self::SUCCESS;
    }
}
