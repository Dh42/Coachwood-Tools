<?php

namespace App\Console\Commands;

use App\Models\GeoBackfillState;
use App\Services\Geo\GeoSalesService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Resumable historical backfill. A single Data Kiosk query can cover
 * several months in one call (confirmed live in the legacy build: a
 * 6-month country+province pull took ~31s), so this chunks by calendar
 * months per call (default 3), not by week, to minimize the number of
 * rate-limited createQuery calls needed to cover a long history.
 *
 * Resumable via geo_backfill_state: tracks the earliest period_start
 * successfully ingested per grain, so a failure partway through does NOT
 * require restarting from "today" and re-pulling everything already
 * ingested. FSA grain deliberately not offered here as a standing job —
 * on-demand/drill only, per the volume-control guidance in
 * GeoSalesService's docblock.
 */
class GeoBackfillCommand extends Command
{
    protected $signature = 'geo:backfill {grain : country_province|province_city|fsa} {target_start=2025-01-01} {chunk_months=3}
        {--restart : Pull the whole history again from today back, to replace the US-dollar revenue copied from the old app with CAD (found issue 45)}';

    protected $description = 'Resumable historical backfill of Geo Sales Intelligence data for one grain';

    public function handle(GeoSalesService $service): int
    {
        $grain = $this->argument('grain');
        if (! in_array($grain, ['country_province', 'province_city', 'fsa'], true)) {
            $this->error('grain must be one of: country_province, province_city, fsa');

            return self::FAILURE;
        }

        $targetStart = $this->argument('target_start');
        $chunkMonths = (int) $this->argument('chunk_months');

        $state = GeoBackfillState::find($grain);
        if ($state && $this->option('restart')) {
            $state->update(['earliest_pulled' => now()->toDateString(), 'target_start' => $targetStart, 'last_error' => null]);
            $this->info("Restarting {$grain}: pulling again from today back to {$targetStart}.");
        }
        if (! $state) {
            $state = GeoBackfillState::create(['grain' => $grain, 'earliest_pulled' => now()->toDateString(), 'target_start' => $targetStart]);
            $this->info("No prior state for {$grain} — starting fresh from today back to {$targetStart}.");
        } else {
            $this->info("Resuming {$grain} backfill — already have data back to {$state->earliest_pulled->toDateString()}, target is {$state->target_start->toDateString()}.");
        }

        $earliestPulled = $state->earliest_pulled;
        $target = Carbon::parse($targetStart);

        if ($earliestPulled->lte($target)) {
            $this->info("Already reached target ({$targetStart}) for {$grain} — pulling is done, just refreshing geo_sales_current.");
            $refreshed = $service->refreshCurrentTable($grain);
            $this->info("geo_sales_current refreshed ({$refreshed} row(s)). Done.");

            return self::SUCCESS;
        }

        $cursorEnd = $earliestPulled->copy()->subDay();

        while ($cursorEnd->gt($target)) {
            $cursorStart = $cursorEnd->copy()->subMonthsNoOverflow($chunkMonths)->addDay();
            if ($cursorStart->lt($target)) {
                $cursorStart = $target->copy();
            }

            $startStr = $cursorStart->toDateString();
            $endStr = $cursorEnd->toDateString();
            $this->info("Pulling {$grain}: {$startStr} to {$endStr}...");

            try {
                $result = $service->runGrainPull($grain, $startStr, $endStr);
                $this->info("  Inserted {$result['inserted']} row(s).");
                $state->update(['earliest_pulled' => $startStr, 'last_run_at' => now(), 'last_error' => null]);
            } catch (\Throwable $e) {
                $this->error("  FAILED: {$e->getMessage()}");
                $state->update(['last_run_at' => now(), 'last_error' => $e->getMessage()]);
                $this->warn("Stopping — re-run this command later to resume from {$endStr} backward (state is saved).");

                return self::FAILURE;
            }

            $cursorEnd = $cursorStart->copy()->subDay();
            if ($cursorEnd->gt($target)) {
                sleep(5);
            }
        }

        $this->info("Refreshing geo_sales_current for {$grain}...");
        $refreshed = $service->refreshCurrentTable($grain);
        $this->info("Backfill for {$grain} reached target ({$targetStart}). geo_sales_current refreshed ({$refreshed} row(s)). Done.");

        return self::SUCCESS;
    }
}
