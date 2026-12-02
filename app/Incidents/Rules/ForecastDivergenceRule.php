<?php

namespace App\Incidents\Rules;

use App\Forecast\Engine\AmazonVintages;
use App\Incidents\Context;
use App\Incidents\Signal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Forecast divergence (spec 11.1): on an ASIN in the 80% of the last 52
 * weeks' revenue, the live demand forecast and Amazon's own forecast for the
 * next divergence_weeks differ by more than divergence_pct of Amazon's.
 * Money: the unit difference × contribution, as decision exposure (a
 * production decision made on the wrong forecast), in the weighted figure.
 */
final class ForecastDivergenceRule implements Rule
{
    public function __construct(private readonly AmazonVintages $vintages) {}

    public function key(): string
    {
        return 'forecast_divergence';
    }

    public function label(): string
    {
        return 'Forecast divergence';
    }

    public function version(): string
    {
        return 'forecast_divergence@1';
    }

    public function needsCompleteSales(): bool
    {
        return true;
    }

    public function evaluate(Context $context): array
    {
        $p = $context->params;
        $material = $this->material($context);
        if ($material === [] || $context->demandRun() === null) {
            return [];
        }
        $sunday = $context->today->startOfWeek(CarbonImmutable::SUNDAY)->toDateString();
        $amazon = $this->vintages->at($sunday, $material, $p->divergence_weeks);
        $generation = $this->vintages->generationAt($sunday);
        $signals = [];
        foreach ($material as $asin) {
            $weeks = array_slice($context->demandWeeks($asin), 0, $p->divergence_weeks);
            $amazonWeeks = collect($amazon[$asin] ?? [])->filter(fn ($w) => $w['mean'] !== null);
            if (count($weeks) < $p->divergence_weeks || $amazonWeeks->count() < $p->divergence_weeks) {
                continue;
            }
            $ours = round(array_sum(array_column($weeks, 'mean')), 1);
            $theirs = round((float) $amazonWeeks->take($p->divergence_weeks)->sum('mean'), 1);
            if ($theirs <= 0 || abs($ours - $theirs) / $theirs * 100 <= $p->divergence_pct) {
                continue;
            }
            $gap = abs($ours - $theirs);
            $signals[] = new Signal(
                type: $this->key(), key: 'forecast_divergence:'.$asin, asin: $asin,
                summary: sprintf('Our demand forecast for the next %d weeks is %s units; Amazon\'s is %s (%s%d%%).', $p->divergence_weeks,
                    number_format($ours), number_format($theirs), $ours > $theirs ? '+' : '−', (int) round($gap / $theirs * 100)),
                evidence: [
                    'demand_run_id' => $context->demandRun()->id, 'model' => $context->demandRun()->model_key, 'ours' => $ours,
                    'amazon' => $theirs, 'amazon_generation' => $generation, 'gap_units' => $gap, 'contribution' => $context->contribution($asin),
                    'exposure_kind' => 'decision exposure',
                ],
                weightedExposure: $context->contributionOf($asin, $gap),
                urgency: 0.3, quality: $context->quality($asin, 0.8), irreversibility: 0.2,
                sourceTable: 'forecast_result_weeks', sourceId: $context->demandRun()->id,
            );
        }

        return $signals;
    }

    /** @return list<string> active ASINs making 80% of the last 52 weeks' ordered revenue */
    private function material(Context $context): array
    {
        $revenue = DB::table('amazon_asin_daily_facts')->whereBetween('fact_date', [$context->today->subWeeks(52)->toDateString(), $context->today->toDateString()])
            ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')->whereNotNull('sales_observed_at')
            ->groupBy('asin')->selectRaw('asin, SUM(ordered_revenue) AS revenue')->pluck('revenue', 'asin')
            ->map(fn ($r) => (float) $r)->filter(fn ($r, $asin) => $r > 0 && $context->product($asin) !== null)->sortDesc();
        $total = $revenue->sum();
        $out = [];
        $running = 0.0;
        foreach ($revenue as $asin => $r) {
            if ($total <= 0 || $running >= 0.8 * $total) {
                break;
            }
            $out[] = (string) $asin;
            $running += $r;
        }

        return $out;
    }
}
