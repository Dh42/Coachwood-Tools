<?php

namespace App\Console\Commands;

use App\Forecast\Engine\Backtester;
use Illuminate\Console\Command;

/**
 * forecast:backtest (spec 9.6): scores every demand model, refitted at each
 * weekly origin, and the PO simulators' saved runs, against what happened.
 * Reads this app's tables only. The Accuracy Lab, the gates and the next
 * forecast:run's ranges read the latest backtest that finished.
 */
class ForecastBacktestCommand extends Command
{
    protected $signature = 'forecast:backtest';

    protected $description = 'Backtests the demand models and scores the PO simulators, for the Forecast Accuracy Lab';

    public function handle(Backtester $backtester): int
    {
        $bt = $backtester->run();
        $this->info(sprintf('Backtest #%d (%s): %d origin(s) from %s to %s, %d ASIN(s), damped alpha %s, in %.1f s.',
            $bt->id, $bt->label, $bt->origin_count, $bt->origin_from?->toDateString() ?? '-', $bt->origin_to?->toDateString() ?? '-',
            $bt->asin_count, $bt->damped_alpha ?? '-', $bt->duration_ms / 1000));
        if ($bt->message) {
            $this->warn($bt->message);
        }
        $this->line(sprintf('Peak memory %d MB.', intdiv(memory_get_peak_usage(true), 1048576)));

        return self::SUCCESS;
    }
}
