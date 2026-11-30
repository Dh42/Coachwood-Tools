<?php

namespace App\Console\Commands;

use App\Forecast\Engine\ForecastRunner;
use Illuminate\Console\Command;

/**
 * forecast:run (Phase 3, batch 5; spec 9.1): every demand model forecasts
 * 26 weeks per active ASIN from the last complete week. Reads this app's
 * tables only. The live model's run is marked live; the rest are shadow
 * runs for the Accuracy Lab. B.1: when the latest week isn't complete,
 * every run is saved as source_incomplete with no numbers, and the command
 * fails so the scheduler emails admins.
 */
class ForecastRunCommand extends Command
{
    protected $signature = 'forecast:run {--force : Run again for an origin already run}';

    protected $description = 'Forecasts weekly demand per active ASIN with every demand model (the live one and the shadow ones)';

    public function handle(ForecastRunner $runner): int
    {
        $runs = $runner->run(force: (bool) $this->option('force'));
        if ($runs === []) {
            $this->info('Every model has already run for this week. Nothing to do (--force runs again).');

            return self::SUCCESS;
        }

        $this->table(['Run', 'Model', 'Origin', 'Live', 'Status', 'ASINs'], array_map(fn ($r) => [
            $r->id, $r->model_key, $r->origin_date->toDateString(), $r->is_live ? 'yes' : '', $r->status, $r->asin_count,
        ], $runs));

        $incomplete = collect($runs)->firstWhere('status', 'source_incomplete');
        if ($incomplete !== null) {
            $this->error($incomplete->message);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
