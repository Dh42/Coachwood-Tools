<?php

namespace App\Incidents\Rules;

use App\Incidents\Context;
use App\Incidents\Signal;
use App\Services\Ppm\PpmService;

/**
 * Low Amazon margin (spec 11.1): Net PPM Monitor's risk band over the last
 * 13 weeks is warning or critical, with its minimum shipped units (the PPM
 * settings: 15%, 5% and 30 units today). Amazon orders less of what it
 * doesn't make money on, so the money is the expected wholesale units over
 * the exposure window, at cost (gross) and contribution × a probability by
 * band (weighted).
 */
final class LowMarginRule implements Rule
{
    public function __construct(private readonly PpmService $ppm) {}

    public function key(): string
    {
        return 'low_margin';
    }

    public function label(): string
    {
        return 'Low Amazon margin';
    }

    public function version(): string
    {
        return 'low_margin@1';
    }

    public function needsCompleteSales(): bool
    {
        return true;
    }

    public function evaluate(Context $context): array
    {
        $p = $context->params;
        $t = $context->today;
        $rows = $this->ppm->getPositionByAsin($t->subWeeks(13)->toDateString(), $t->toDateString(), $t->subWeeks(26)->toDateString(), $t->subWeeks(13)->subDay()->toDateString());
        $signals = [];
        foreach ($rows as $r) {
            if (! in_array($r['risk_band'], ['warning', 'critical'], true) || $context->product($r['asin']) === null) {
                continue;
            }
            $critical = $r['risk_band'] === 'critical';
            $probability = $critical ? $p->low_margin_critical_probability : $p->low_margin_warning_probability;
            $units = $context->expectedWholesaleUnits($r['asin'], $t, $t->addDays($p->exposure_window_days));
            $signals[] = new Signal(
                type: $this->key(), key: 'low_margin:'.$r['asin'], asin: $r['asin'],
                summary: sprintf('Amazon\'s net PPM is %s over 13 weeks (%s).', $r['net_ppm'] === null ? 'unknown' : number_format($r['net_ppm'] * 100, 1).'%', $critical ? 'critical' : 'warning')
                    .($r['primary_driver_label'] ? ' Main driver: '.$r['primary_driver_label'].'.' : ''),
                evidence: [
                    'risk_band' => $r['risk_band'], 'net_ppm' => $r['net_ppm'], 'prior_net_ppm' => $r['prior_net_ppm'], 'unsupported_ppm' => $r['unsupported_ppm'],
                    'units_13w' => $r['units'], 'asp' => $r['asp'], 'primary_driver' => $r['primary_driver_label'],
                    'expected_wholesale_units' => $units, 'window_days' => $p->exposure_window_days, 'po_run_id' => $context->poRun()?->id,
                    'contribution' => $context->contribution($r['asin']), 'probability' => $probability,
                ],
                weightedExposure: $context->contributionOf($r['asin'], $units, $probability),
                grossAtRisk: $context->wholesaleValue($r['asin'], $units),
                urgency: $critical ? 0.6 : 0.3, quality: $context->quality($r['asin']), irreversibility: 0.3,
                sourceTable: 'amazon_asin_weekly_metrics',
            );
        }

        return $signals;
    }
}
