<?php

namespace App\Incidents\Rules;

use App\Deductions\Categories;
use App\Deductions\DeductionStats;
use App\Incidents\Context;
use App\Incidents\Signal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Deduction anomaly (spec 11.1, the tenth type), from the Deductions
 * Tracker. Two findings per deduction category, each grouped as one
 * incident per category (deductions carry no ASIN):
 *
 * - **Rate jump [A]:** the last complete month's rate is at least
 *   deduction_jump_pct above the average of the deduction_baseline_months
 *   before it, by at least deduction_jump_min_pts points, and the excess is
 *   at least deduction_min_amount. Needs three earlier months with paid
 *   invoices. Realized loss is the excess; weighted exposure assumes it
 *   repeats next month.
 * - **Dispute clock [A]:** shortages and chargebacks nobody has disputed,
 *   past deduction_dispute_warn_days since payment. Amazon's dispute window
 *   is taken as deduction_dispute_window_days: inside it the amount is
 *   weighted exposure (recoverable if disputed); past it, realized loss.
 *   Lines more than 60 days past the window are left out.
 *
 * Remittances aren't sales, so the completeness hold doesn't apply.
 */
final class DeductionAnomalyRule implements Rule
{
    public function __construct(private readonly DeductionStats $stats) {}

    public function key(): string
    {
        return 'deduction_anomaly';
    }

    public function label(): string
    {
        return 'Deduction anomaly';
    }

    public function version(): string
    {
        return 'deduction_anomaly@1';
    }

    public function needsCompleteSales(): bool
    {
        return false;
    }

    public function evaluate(Context $context): array
    {
        $p = $context->params;
        $signals = [];

        $monthly = $this->stats->monthly($p->deduction_baseline_months + 1, $context->today->startOfMonth()->subDay());
        $months = $monthly['months'];
        $last = array_pop($months);
        $invoiced = $monthly['invoiced'][$last] ?? 0.0;
        $baselineMonths = array_values(array_filter($months, fn ($m) => $monthly['invoiced'][$m] > 0));
        if ($invoiced > 0 && count($baselineMonths) >= 3) {
            foreach (Categories::DEDUCTIONS as $category) {
                $rate = $monthly['rate'][$category][$last] ?? null;
                $baseline = array_sum(array_map(fn ($m) => $monthly['rate'][$category][$m] ?? 0, $baselineMonths)) / count($baselineMonths);
                if ($rate === null) {
                    continue;
                }
                $excess = ($rate - $baseline) / 100 * $invoiced;
                if ($rate >= $baseline * (1 + $p->deduction_jump_pct / 100) && $rate - $baseline >= $p->deduction_jump_min_pts && $excess >= $p->deduction_min_amount) {
                    $label = Categories::LABELS[$category];
                    $signals[] = new Signal(
                        type: $this->key(), key: 'deductions:'.$category.':jump:'.$last, asin: null, subject: 'deductions:'.$category,
                        summary: sprintf('%s deductions were %.2f%% of invoices paid in %s, against %.2f%% over the %d months before.',
                            $label, $rate, CarbonImmutable::parse($last.'-01')->format('M Y'), $baseline, count($baselineMonths)),
                        evidence: ['category' => $category, 'month' => $last, 'rate_pct' => round($rate, 3), 'baseline_pct' => round($baseline, 3),
                            'baseline_months' => $baselineMonths, 'invoiced' => round($invoiced, 2), 'category_amount' => round($monthly['by_category'][$category][$last], 2),
                            'excess' => round($excess, 2)],
                        weightedExposure: round($excess, 2), realizedLoss: round($excess, 2),
                        urgency: 0.4, quality: 0.7, irreversibility: 0.5, sourceTable: 'remittance_lines',
                    );
                }
            }
        }

        $today = $context->today->startOfDay();
        $warnBefore = $today->subDays($p->deduction_dispute_warn_days)->toDateString();
        $windowStart = $today->subDays($p->deduction_dispute_window_days);
        $lines = DB::table('remittance_lines as l')->join('remittances as r', 'r.id', '=', 'l.remittance_id')
            ->whereIn('l.category', Categories::DISPUTABLE)->where('l.dispute_status', 'undisputed')
            ->where('r.payment_date', '<=', $warnBefore)->where('r.payment_date', '>=', $windowStart->subDays(60)->toDateString())
            ->get(['l.id', 'l.category', 'l.amount', 'l.invoice_number', 'r.payment_date']);
        foreach ($lines->groupBy('category') as $category => $group) {
            $open = $group->filter(fn ($l) => $l->payment_date >= $windowStart->toDateString());
            $past = $group->filter(fn ($l) => $l->payment_date < $windowStart->toDateString());
            $openAmount = $open->sum(fn ($l) => abs((float) $l->amount));
            $pastAmount = $past->sum(fn ($l) => abs((float) $l->amount));
            if ($openAmount + $pastAmount < $p->deduction_min_amount) {
                continue;
            }
            $closes = $open->isEmpty() ? null : CarbonImmutable::parse($open->min('payment_date'))->addDays($p->deduction_dispute_window_days);
            $label = Categories::LABELS[$category];
            $signals[] = new Signal(
                type: $this->key(), key: 'deductions:'.$category.':undisputed', asin: null, subject: 'deductions:'.$category,
                summary: sprintf('%d %s deduction(s) not disputed, %d day(s) or more after payment.', $group->count(), mb_strtolower($label), $p->deduction_dispute_warn_days)
                    .($closes !== null ? sprintf(' The oldest still open closes around %s.', $closes->format('M j')) : ' All are past the dispute window.'),
                evidence: ['category' => $category, 'lines' => $group->count(), 'inside_window' => $open->count(), 'past_window' => $past->count(),
                    'inside_amount' => round($openAmount, 2), 'past_amount' => round($pastAmount, 2), 'window_days' => $p->deduction_dispute_window_days,
                    'line_ids' => $group->pluck('id')->take(50)->all()],
                weightedExposure: $openAmount > 0 ? round($openAmount, 2) : null, realizedLoss: $pastAmount > 0 ? round($pastAmount, 2) : null,
                urgency: $closes !== null ? max(0.5, min(1.0, 1 - $today->diffInDays($closes, false) / max(1, $p->deduction_dispute_window_days))) : 0.3,
                quality: 0.7, irreversibility: $open->isNotEmpty() ? 0.9 : 1.0, sourceTable: 'remittance_lines',
            );
        }

        return $signals;
    }
}
