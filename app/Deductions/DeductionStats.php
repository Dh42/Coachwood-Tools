<?php

namespace App\Deductions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Deductions Tracker's figures (spec 12.1, 12.5), by payment month.
 *
 * A rate is what Amazon deducted as a share of the invoices it paid in the
 * same months: deductions ÷ the payment lines' invoice amounts [A]. That is
 * the base the rate boxes apply to (shipped COGS is what Amazon is invoiced),
 * paid rather than shipped, so a month can lead or lag Net Realized Price's
 * weeks. Early pay is the terms discount Amazon took on the payment lines.
 */
final class DeductionStats
{
    /**
     * @return array{months: list<string>, invoiced: array<string, float>, by_category: array<string, array<string, float>>, rate: array<string, array<string, ?float>>, early_pay: array<string, float>}
     */
    public function monthly(int $months = 12, ?CarbonImmutable $until = null): array
    {
        $until = ($until ?? CarbonImmutable::now())->endOfMonth();
        $from = $until->startOfMonth()->subMonths($months - 1);
        $rows = DB::table('remittance_lines as l')->join('remittances as r', 'r.id', '=', 'l.remittance_id')
            ->whereBetween('r.payment_date', [$from->toDateString(), $until->toDateString()])
            ->get(['r.payment_date', 'l.category', 'l.amount', 'l.terms_discount']);

        $monthKeys = [];
        for ($m = $from; $m->lte($until); $m = $m->addMonth()) {
            $monthKeys[] = $m->format('Y-m');
        }
        $invoiced = array_fill_keys($monthKeys, 0.0);
        $earlyPay = array_fill_keys($monthKeys, 0.0);
        $byCategory = array_fill_keys(Categories::DEDUCTIONS, array_fill_keys($monthKeys, 0.0));
        foreach ($rows as $row) {
            $month = substr((string) $row->payment_date, 0, 7);
            if ($row->category === Categories::PAYMENT) {
                $invoiced[$month] += (float) $row->amount;
                $earlyPay[$month] += abs((float) $row->terms_discount);
            } else {
                $byCategory[$row->category][$month] = ($byCategory[$row->category][$month] ?? 0) + abs((float) $row->amount);
            }
        }

        $rate = [];
        foreach ($byCategory + ['early_pay' => $earlyPay] as $category => $amounts) {
            foreach ($amounts as $month => $amount) {
                $rate[$category][$month] = $invoiced[$month] > 0 ? $amount / $invoiced[$month] * 100 : null;
            }
        }

        return ['months' => $monthKeys, 'invoiced' => $invoiced, 'by_category' => $byCategory, 'rate' => $rate, 'early_pay' => $earlyPay];
    }

    /**
     * Actual rate per Net Realized Price rate box over the last complete
     * months, or null for a box when no paid invoices fall in them.
     *
     * @return array{from: string, to: string, invoiced: float, rates: array<string, ?float>, unassigned: float, lines: int}
     */
    public function actualNrpRates(int $months = 3, ?CarbonImmutable $today = null): array
    {
        $to = ($today ?? CarbonImmutable::now())->startOfMonth()->subDay();
        $from = $to->startOfMonth()->subMonths($months - 1);
        $lines = DB::table('remittance_lines as l')->join('remittances as r', 'r.id', '=', 'l.remittance_id')
            ->whereBetween('r.payment_date', [$from->toDateString(), $to->toDateString()])
            ->get(['l.category', 'l.nrp_rate_key', 'l.amount', 'l.terms_discount']);

        $invoiced = 0.0;
        $sums = array_fill_keys(Categories::NRP_RATE_KEYS, 0.0);
        $unassigned = 0.0;
        foreach ($lines as $l) {
            if ($l->category === Categories::PAYMENT) {
                $invoiced += (float) $l->amount;
                $sums['early_pay'] += abs((float) $l->terms_discount);
            } elseif ($l->nrp_rate_key !== null && isset($sums[$l->nrp_rate_key])) {
                $sums[$l->nrp_rate_key] += abs((float) $l->amount);
            } else {
                $unassigned += abs((float) $l->amount);
            }
        }

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'invoiced' => $invoiced, 'lines' => $lines->count(),
            'rates' => array_map(fn ($s) => $invoiced > 0 ? $s / $invoiced * 100 : null, $sums),
            'unassigned' => $invoiced > 0 ? $unassigned / $invoiced * 100 : 0.0,
        ];
    }

    /**
     * Deductions not disputed yet, oldest first, with their age in days from
     * the payment date.
     *
     * @return Collection<int, object>
     */
    public function undisputed(?string $category = null, int $limit = 300)
    {
        $today = CarbonImmutable::now()->startOfDay();

        return DB::table('remittance_lines as l')->join('remittances as r', 'r.id', '=', 'l.remittance_id')
            ->where('l.dispute_status', 'undisputed')
            ->when($category !== null, fn ($q) => $q->where('l.category', $category))
            ->orderBy('r.payment_date')->orderBy('l.id')->limit($limit)
            ->get(['l.*', 'r.payment_date', 'r.payment_number'])
            ->each(fn ($l) => $l->age_days = (int) CarbonImmutable::parse($l->payment_date)->diffInDays($today));
    }
}
