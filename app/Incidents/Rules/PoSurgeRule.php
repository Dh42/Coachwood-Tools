<?php

namespace App\Incidents\Rules;

use App\Incidents\Context;
use App\Incidents\Signal;
use App\Models\PoForecastRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PO surge (spec 11.1): POs received in the last po_surge_lookback_days ask
 * for more than the stored forecast expected, or more than PO Checker found
 * eligible in Cin7.
 *
 * - Forecast: the PO forecast run in effect on the first order date, its
 *   algorithmic units over the 4 weeks from that date; a surge is
 *   po_surge_pct or more above that.
 * - Cin7: where PO Checker checked these POs, the units asked for above its
 *   eligible stock.
 *
 * The shortfall units are what BioSteel may not fill: above eligible stock
 * when that's known, else above the forecast. Money: those units ×
 * contribution (weighted) and × cost (gross).
 */
final class PoSurgeRule implements Rule
{
    public function key(): string
    {
        return 'po_surge';
    }

    public function label(): string
    {
        return 'PO surge';
    }

    public function version(): string
    {
        return 'po_surge@1';
    }

    public function needsCompleteSales(): bool
    {
        return false;
    }

    public function evaluate(Context $context): array
    {
        $p = $context->params;
        $since = $context->today->subDays($p->po_surge_lookback_days)->toDateString();
        $lines = DB::table('amazon_po_lines_latest')->where('order_date', '>=', $since)->where('order_date', '<=', $context->today->toDateString())
            ->where('requested_quantity', '>', 0)->get(['po_number', 'asin', 'sku', 'order_date', 'requested_quantity'])->groupBy('asin');
        $signals = [];
        foreach ($lines as $asin => $rows) {
            if ($context->product($asin) === null) {
                continue;
            }
            $requested = (int) $rows->sum('requested_quantity');
            $first = CarbonImmutable::parse($rows->min('order_date'));
            $poNumbers = $rows->pluck('po_number')->unique()->values()->all();

            $run = PoForecastRun::live()->where('run_at', '<', $first->addDay()->startOfDay())->orderByDesc('run_at')->orderByDesc('id')->first();
            $expected = null;
            if ($run !== null) {
                $json = DB::table('po_forecast_results')->where('run_id', $run->id)->where('asin', $asin)->value('algorithmic_events_json');
                if ($json !== null) {
                    $to = $first->addDays(27)->toDateString();
                    $expected = (float) collect(json_decode((string) $json, true) ?: [])
                        ->filter(fn ($e) => substr((string) $e['date'], 0, 10) >= $first->toDateString() && substr((string) $e['date'], 0, 10) <= $to)->sum('units');
                }
            }
            $overForecast = $expected !== null && $requested > $expected * (1 + $p->po_surge_pct / 100) ? $requested - $expected : null;

            $check = $this->cin7($poNumbers, $asin);
            $overStock = $check !== null && $check['requested'] > $check['eligible'] ? $check['requested'] - $check['eligible'] : null;

            if ($overForecast === null && $overStock === null) {
                continue;
            }
            $shortfall = $overStock ?? $overForecast;
            $parts = [];
            if ($overForecast !== null) {
                $parts[] = sprintf('%s units against %s forecast for those 4 weeks', number_format($requested), number_format($expected));
            }
            if ($overStock !== null) {
                $parts[] = sprintf('%s more than PO Checker found in Cin7 (%s eligible)', number_format($overStock), number_format($check['eligible']));
            }
            $signals[] = new Signal(
                type: $this->key(), key: 'po_surge:'.$asin.':'.$first->toDateString(), asin: $asin,
                summary: 'PO surge: '.implode('; ', $parts).'.',
                evidence: [
                    'po_numbers' => $poNumbers, 'first_order_date' => $first->toDateString(), 'requested_units' => $requested,
                    'po_run_id' => $run?->id, 'forecast_units_4w' => $expected, 'cin7' => $check, 'shortfall_units' => $shortfall,
                    'contribution' => $context->contribution($asin),
                ],
                weightedExposure: $context->contributionOf($asin, $shortfall),
                grossAtRisk: $context->wholesaleValue($asin, $shortfall),
                urgency: $overStock !== null ? 0.8 : 0.5, quality: $context->quality($asin, $overStock !== null ? 1.0 : 0.8), irreversibility: 0.6,
                sourceTable: 'amazon_po_lines', subject: null,
            );
        }

        return $signals;
    }

    /**
     * PO Checker's latest check of these POs for the ASIN's SKU: units asked
     * for and Cin7 stock found eligible. Null when they weren't checked.
     *
     * @param  list<string>  $poNumbers
     * @return array{import_id: int, amazon_sku: string, requested: int, eligible: float}|null
     */
    private function cin7(array $poNumbers, string $asin): ?array
    {
        $line = DB::table('po_import_lines')->whereIn('po_number', $poNumbers)->where('asin', $asin)->orderByDesc('import_id')->first(['import_id', 'amazon_sku']);
        if ($line === null) {
            return null;
        }
        $check = DB::table('po_sku_checks')->where('import_id', $line->import_id)->where('amazon_sku', $line->amazon_sku)->first();
        if ($check === null || $check->eligible_stock === null) {
            return null;
        }

        return [
            'import_id' => (int) $line->import_id, 'amazon_sku' => $line->amazon_sku,
            'requested' => (int) DB::table('po_import_lines')->where('import_id', $line->import_id)->where('amazon_sku', $line->amazon_sku)->sum('requested_qty'),
            'eligible' => (float) $check->eligible_stock,
        ];
    }
}
