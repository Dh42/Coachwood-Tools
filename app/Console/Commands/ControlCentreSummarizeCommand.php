<?php

namespace App\Console\Commands;

use App\Services\ControlCentre\AiSummaryService;
use App\Services\ControlCentre\ProductCards;
use Illuminate\Console\Command;

/**
 * Nightly: the AI summary at the bottom of each Control Centre product card
 * (the old vc-birdseye:summarize). Its input is the same cards the page
 * shows; an unchanged card isn't sent again.
 */
class ControlCentreSummarizeCommand extends Command
{
    protected $signature = 'control-centre:summarize {--asin=}';

    protected $description = 'Generates the AI summary shown on each Control Centre product card';

    public function handle(ProductCards $cards, AiSummaryService $summaries): int
    {
        $all = $cards->allWithFlags();
        if ($asin = $this->option('asin')) {
            $all = array_values(array_filter($all, fn ($c) => $c['product']->asin === $asin));
        }
        if (empty($all)) {
            $this->error('No matching active product(s) found.');

            return self::FAILURE;
        }

        $result = $summaries->generateForCards($all);
        $this->info("Generated {$result['generated']} summary/summaries, {$result['skipped']} unchanged and skipped.");
        if ($result['failed']) {
            $this->warn('Failed (previous summary kept, if any): '.implode(', ', array_map(
                fn (string $asin) => "{$asin} ({$result['failure_reasons'][$asin]})",
                $result['failed']
            )));
        }

        return $result['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
