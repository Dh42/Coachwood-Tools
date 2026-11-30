<?php

namespace App\Console\Commands;

use App\Services\Geo\GeoSalesService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-time repair: on this deployment, geo:backfill/geo:snapshot pulled
 * real SP-API history before geo:import-legacy-data ever ran, so
 * geo_province_lookup/geo_city_lookup were empty at ingest time.
 * normalizeProvince()/normalizeCity() silently return null on a lookup
 * miss (by design — an unmapped value must never block ingestion), so
 * every already-ingested row got ship_to_province_code (and, cascading
 * from that, ship_to_city_normalized) = NULL. The dashboard requires a
 * non-null province_code, so every view went silently blank even though
 * geo_sales_current had ~443K rows.
 *
 * geo_sales_snapshots is append-only by design (Amazon itself
 * retroactively restates vendor analytics, and "latest pulled_at wins" is
 * exactly how that's modeled — see GeoSalesService::refreshCurrentTable())
 * — so this does NOT UPDATE existing rows. It inserts one corrected
 * *restatement* row per currently-null-province row in geo_sales_current,
 * sharing the same natural key (grain/asin/raw values/period_start) so it
 * wins the existing latest-pulled_at dedup on the next refresh. No SP-API
 * calls — purely re-applies normalization now that the lookup tables are
 * actually populated. Safe to re-run: only targets rows still showing a
 * NULL province_code, and a raw value with no lookup match is left alone
 * (needs a human to add it to geo_province_lookup, not a re-run of this).
 */
class GeoRepairNormalizationCommand extends Command
{
    protected $signature = 'geo:repair-normalization';

    protected $description = 'Re-applies province/city normalization to already-ingested rows via restatement inserts, then rebuilds geo_sales_current (no SP-API calls)';

    public function handle(GeoSalesService $service): int
    {
        $pulledAt = now();
        $batch = [];
        $batchSize = 500;
        $inserted = 0;
        $unmapped = 0;

        $flush = function () use (&$batch, &$inserted) {
            if (empty($batch)) {
                return;
            }
            $inserted += DB::table('geo_sales_snapshots')->insertOrIgnore($batch);
            $batch = [];
        };

        DB::table('geo_sales_current')
            ->whereNull('ship_to_province_code')
            ->whereNotNull('ship_to_province_raw')
            ->orderBy('id')
            ->chunkById(2000, function ($rows) use (&$batch, &$inserted, &$unmapped, $flush, $service, $pulledAt, $batchSize) {
                foreach ($rows as $row) {
                    $provinceCode = $service->normalizeProvince($row->ship_to_province_raw);
                    if ($provinceCode === null) {
                        $unmapped++;

                        continue;
                    }
                    $cityNormalized = $service->normalizeCity($row->ship_to_city_raw, $provinceCode);

                    $batch[] = [
                        'grain' => $row->grain, 'source_view' => $row->source_view, 'schema_version' => $row->schema_version,
                        'query_hash' => $row->query_hash, 'asin' => $row->asin,
                        'ship_to_country_code' => $row->ship_to_country_code,
                        'ship_to_province_raw' => $row->ship_to_province_raw, 'ship_to_province_code' => $provinceCode,
                        'ship_to_city_raw' => $row->ship_to_city_raw, 'ship_to_city_normalized' => $cityNormalized,
                        'ship_to_fsa_raw' => $row->ship_to_fsa_raw, 'ship_to_fsa_valid' => $row->ship_to_fsa_valid,
                        'period_start' => $row->period_start, 'period_end' => $row->period_end,
                        'units' => $row->units, 'revenue_amount' => $row->revenue_amount, 'revenue_currency' => $row->revenue_currency,
                        'pulled_at' => $pulledAt,
                    ];
                    if (count($batch) >= $batchSize) {
                        $flush();
                    }
                }
            });
        $flush();

        $this->info("Inserted {$inserted} corrected restatement row(s). {$unmapped} row(s) had a province_raw value with no geo_province_lookup match (left untouched).");

        $this->info('Rebuilding geo_sales_current...');
        $refreshed = $service->refreshCurrentTable();
        $this->info("geo_sales_current refreshed ({$refreshed} row(s)). Done.");

        return self::SUCCESS;
    }
}
