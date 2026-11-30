<?php

namespace App\Forecast\Engine;

use Illuminate\Support\Facades\DB;

/**
 * Amazon's own forecast as it stood on a date: the latest generation pulled
 * on or before it, highest revision (Phase 1's amazon-forecast source). It
 * can only be scored from its first stored generation onward (spec 9.6).
 */
final class AmazonVintages
{
    /**
     * @param  list<string>  $asins
     * @return array<string, array<string, array{mean: ?float, p70: ?float, p80: ?float, p90: ?float}>> ASIN => week start => forecast
     */
    public function at(string $date, array $asins, int $weeksAhead): array
    {
        $generation = DB::table('amazon_forecast_vintages')->where('generation_date', '<=', $date)->where('selling_program', 'RETAIL')->max('generation_date');
        if ($generation === null) {
            return [];
        }
        $wanted = array_flip($asins);
        $out = [];
        foreach (DB::table('amazon_forecast_vintages')->where('generation_date', $generation)->where('selling_program', 'RETAIL')
            ->where('target_week_start', '>=', $date)->where('target_week_start', '<=', gmdate('Y-m-d', strtotime($date.' UTC') + 7 * 86400 * ($weeksAhead + 1)))
            ->orderBy('revision_number')->get(['asin', 'target_week_start', 'mean_units', 'p70_units', 'p80_units', 'p90_units']) as $r) {
            if (isset($wanted[$r->asin])) {
                $out[$r->asin][substr((string) $r->target_week_start, 0, 10)] = [
                    'mean' => self::num($r->mean_units), 'p70' => self::num($r->p70_units), 'p80' => self::num($r->p80_units), 'p90' => self::num($r->p90_units),
                ];
            }
        }

        return $out;
    }

    public function generationAt(string $date): ?string
    {
        $g = DB::table('amazon_forecast_vintages')->where('generation_date', '<=', $date)->where('selling_program', 'RETAIL')->max('generation_date');

        return $g === null ? null : substr((string) $g, 0, 10);
    }

    private static function num(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }
}
