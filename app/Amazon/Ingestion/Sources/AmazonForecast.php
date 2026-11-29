<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\Source;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Amazon's own demand forecast (GET_VENDOR_FORECASTING_REPORT, retail) into
 * `amazon_forecast_vintages`. The report has no history: a missed pull is
 * lost for good (A.1), so it runs daily (B.1: the old weekly capture had no
 * retry). A corrected forecast under the same generation date becomes a new
 * revision instead of being discarded (B.1: insertOrIgnore).
 */
class AmazonForecast extends Source
{
    public function key(): string
    {
        return 'amazon-forecast';
    }

    public function family(): string
    {
        return 'forecast';
    }

    public function system(): string
    {
        return 'reports_api';
    }

    public function grain(): string
    {
        return self::SNAPSHOT;
    }

    public function reportType(): ?string
    {
        return 'GET_VENDOR_FORECASTING_REPORT';
    }

    public function windows(CarbonImmutable $today): array
    {
        return [new Window($today->startOfDay(), $today->startOfDay())];
    }

    public function request(Window $window): FetchRequest
    {
        // A.1: this report accepts only sellingProgram.
        return new FetchRequest('report', ['reportType' => 'GET_VENDOR_FORECASTING_REPORT', 'body' => ['reportOptions' => ['sellingProgram' => 'RETAIL']]]);
    }

    public function parse(string $content): array
    {
        $rows = [];
        foreach (json_decode($content, true)['forecastByAsin'] ?? [] as $row) {
            $rows[] = [
                'asin' => $row['asin'] ?? null,
                'currency' => null,
                'values' => [
                    'generation_date' => self::date($row['forecastGenerationDate'] ?? null),
                    'target_week_start' => self::date($row['startDate'] ?? null),
                    'target_week_end' => self::date($row['endDate'] ?? null),
                    'mean_units' => self::num($row['meanForecastUnits'] ?? null),
                    'p70_units' => self::num($row['p70ForecastUnits'] ?? null),
                    'p80_units' => self::num($row['p80ForecastUnits'] ?? null),
                    'p90_units' => self::num($row['p90ForecastUnits'] ?? null),
                ],
            ];
        }

        return $rows;
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        self::writeVintages(array_map(fn (array $row) => ['asin' => $row['asin']] + $row['values'], $rows), $requestId, now()->format('Y-m-d H:i:s'));
    }

    /**
     * Inserts each forecast row as revision 1, or as the next revision when
     * Amazon's numbers changed under the same generation date. Unchanged rows
     * are skipped.
     *
     * @param  list<array<string, mixed>>  $rows  asin, generation_date, target_week_start, target_week_end, mean/p70/p80/p90_units
     * @return int rows inserted
     */
    public static function writeVintages(array $rows, ?int $requestId, string $pulledAt): int
    {
        $rows = array_values(array_filter($rows, fn ($r) => $r['generation_date'] !== null && $r['target_week_start'] !== null));
        $inserted = 0;
        // Rows copied from the old app that this pull confirms unchanged are marked as this pull's,
        // so the gate compares them (a pull that matches the old copy exactly otherwise wrote nothing).
        $legacy = DB::table('amazon_report_requests')->where('source_system', 'legacy_import')->pluck('id')->flip();
        $confirms = $requestId !== null && ! isset($legacy[$requestId]);

        foreach (collect($rows)->groupBy('generation_date') as $generation => $group) {
            $latest = [];
            foreach (DB::table('amazon_forecast_vintages')->where('generation_date', $generation)->where('selling_program', 'RETAIL')
                ->whereIn('asin', $group->pluck('asin')->unique()->values()->all())
                ->orderBy('revision_number')->get(['id', 'asin', 'target_week_start', 'revision_number', 'payload_hash', 'request_id']) as $v) {
                $latest[$v->asin.'|'.substr((string) $v->target_week_start, 0, 10)] = $v;
            }

            $batch = [];
            $confirmed = [];
            foreach ($group as $r) {
                $hash = hash('sha256', json_encode([$r['target_week_end'], $r['mean_units'], $r['p70_units'], $r['p80_units'], $r['p90_units']]));
                $current = $latest[$r['asin'].'|'.$r['target_week_start']] ?? null;
                if ($current !== null && $current->payload_hash === $hash) {
                    if ($confirms && $current->request_id !== null && isset($legacy[$current->request_id])) {
                        $confirmed[] = $current->id;
                    }

                    continue;
                }
                $batch[] = [
                    'generation_date' => $generation, 'asin' => $r['asin'],
                    'target_week_start' => $r['target_week_start'], 'target_week_end' => $r['target_week_end'] ?? $r['target_week_start'],
                    'selling_program' => 'RETAIL', 'revision_number' => $current === null ? 1 : $current->revision_number + 1,
                    'mean_units' => $r['mean_units'], 'p70_units' => $r['p70_units'], 'p80_units' => $r['p80_units'], 'p90_units' => $r['p90_units'],
                    'request_id' => $requestId, 'pulled_at' => $r['pulled_at'] ?? $pulledAt, 'payload_hash' => $hash,
                ];
            }
            foreach (array_chunk($batch, 500) as $chunk) {
                DB::table('amazon_forecast_vintages')->insert($chunk);
            }
            foreach (array_chunk($confirmed, 500) as $ids) {
                DB::table('amazon_forecast_vintages')->whereIn('id', $ids)->update(['request_id' => $requestId]);
            }
            $inserted += count($batch);
        }

        return $inserted;
    }
}
