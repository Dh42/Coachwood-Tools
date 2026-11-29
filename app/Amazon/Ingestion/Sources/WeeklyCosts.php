<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;

/**
 * Weekly costs, ASP and net PPM per ASIN into `amazon_asin_weekly_metrics`
 * (the old app's nrp_cost_*), with the old NRP query unchanged.
 *
 * A.1: the lump-sum `contraCogs` and `salesDiscount` are always null in real
 * data, so the stored totals are the per-unit fields times units, as the
 * old app's `effective_*` columns are.
 */
class WeeklyCosts extends DataKioskSource
{
    public const WEEKS = 5;

    public function key(): string
    {
        return 'weekly-costs';
    }

    public function family(): string
    {
        return 'weekly_costs';
    }

    public function grain(): string
    {
        return self::WEEK;
    }

    public function unitsField(): ?string
    {
        return 'shipped_units';
    }

    public function windows(CarbonImmutable $today): array
    {
        return [Window::lastWeeks($today, self::WEEKS)];
    }

    protected function metrics(): array
    {
        $amount = ['amount', 'currencyCode'];

        return [
            'shippedOrders' => ['shippedUnitsWithRevenue' => ['units', 'value' => $amount], 'averageSellingPrice' => $amount],
            'costs' => [
                'shippedCogs' => $amount, 'contraCogs' => $amount, 'contraCogsPerUnit' => $amount, 'netPPM',
                'salesDiscount' => $amount, 'averageSalesDiscount' => $amount,
            ],
        ];
    }

    protected function values(array $m): array
    {
        $values = [];
        // As the old NRP pull: no shipped units on a row Amazon sent is 0 units.
        $units = self::int($m['shippedOrders']['shippedUnitsWithRevenue']['units'] ?? null) ?? 0;
        if (self::has($m, 'shippedOrders')) {
            $values['shipped_units'] = $units;
            $values['shipped_revenue'] = self::amount($m, 'shippedOrders', 'shippedUnitsWithRevenue', 'value', 'amount');
            $values['asp'] = self::amount($m, 'shippedOrders', 'averageSellingPrice', 'amount');
        }
        if (self::has($m, 'costs')) {
            $contraRaw = self::amount($m, 'costs', 'contraCogs', 'amount');
            $contraPerUnit = self::amount($m, 'costs', 'contraCogsPerUnit', 'amount');
            $discountRaw = self::amount($m, 'costs', 'salesDiscount', 'amount');
            $averageDiscount = self::amount($m, 'costs', 'averageSalesDiscount', 'amount');
            $values += [
                'shipped_cogs' => self::amount($m, 'costs', 'shippedCogs', 'amount'),
                'contra_cogs' => $contraRaw ?? ($contraPerUnit !== null && $units !== null ? round($contraPerUnit * $units, 2) : null),
                'contra_cogs_per_unit' => $contraPerUnit,
                'sales_discount' => $discountRaw ?? ($averageDiscount !== null && $units !== null ? round($averageDiscount * $units, 2) : null),
                'average_sales_discount' => $averageDiscount,
                'net_ppm' => self::num($m['costs']['netPPM'] ?? null),
            ];
        }

        return ['values' => $values, 'currency' => $m['shippedOrders']['shippedUnitsWithRevenue']['value']['currencyCode'] ?? $m['costs']['shippedCogs']['currencyCode'] ?? null];
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        WeeklyMetrics::publish('costs', $periodStart, $periodEnd, $rows, $requestId, $quality, $writer);
    }
}
