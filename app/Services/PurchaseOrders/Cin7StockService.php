<?php

namespace App\Services\PurchaseOrders;

use Illuminate\Support\Carbon;

/**
 * The one place PO Checker's Cin7 stock/expiry/caddy logic lives — the
 * legacy tool duplicated this across the main upload path, the session-
 * reload replay, the AJAX SKU-refresh endpoint, and (partially) both CSV
 * exporters ("touch all four spots if it ever changes" was an explicit
 * maintenance warning in its own comments). Every one of those call sites
 * becomes a call into this one service in the port.
 */
class Cin7StockService
{
    /** Amazon expiry-window cutoff — a batch expiring before today + this many days is ineligible. */
    public const MIN_DAYS_TO_EXPIRY = 120;

    /** ASINs sold as single eaches on Amazon but stocked in Cin7 as cases of CADDY_SIZE. */
    public const CADDY_ASINS = ['B0H34RTR5G', 'B0H34P1VL9', 'B0H34SQ3MV', 'B0H34SWDQN'];

    public const CADDY_SIZE = 6;

    public function __construct(private readonly Cin7Client $client) {}

    /**
     * Full eligibility check for one Cin7 SKU against its PO lines —
     * batch/expiry lookup (or the non-batch fallback), caddy conversion,
     * and the proportional accepted-qty distribution across lines. This is
     * the single entry point every PO Checker code path (upload, session
     * reload, AJAX SKU refresh) should call.
     *
     * @param  array<int>  $poAsins  every ASIN appearing on this SKU's PO lines, to detect caddy
     * @param  array<int, array{requested_qty: int}>  $lines
     * @return array{
     *     can_fill: bool, eligible_stock: float, is_caddy: bool, is_non_batch: bool,
     *     batches: array<int, array{batch: string, expiry: Carbon, available: float, ok: bool}>,
     *     accepted_qtys: array<int, int>,
     * }
     */
    public function checkEligibility(string $cin7Sku, array $poAsins, array $lines): array
    {
        $isCaddy = ! empty(array_intersect($poAsins, self::CADDY_ASINS));
        $totalQty = array_sum(array_column($lines, 'requested_qty'));

        $rawBatches = $this->client->fetchBatches($cin7Sku);
        $isNonBatch = false;
        $eligibleStock = 0.0;
        $batches = [];

        if (! empty($rawBatches)) {
            $cutoff = Carbon::today()->addDays(self::MIN_DAYS_TO_EXPIRY);
            $batches = $this->collateBatches($rawBatches, $cutoff);
            if ($isCaddy) {
                foreach ($batches as &$batch) {
                    $batch['available'] *= self::CADDY_SIZE;
                }
                unset($batch);
            }
            $eligibleStock = array_sum(array_map(fn ($b) => $b['ok'] ? $b['available'] : 0.0, $batches));
        } else {
            $isNonBatch = true;
            $nonBatchStock = $this->client->fetchNonBatchStock($cin7Sku);
            if ($nonBatchStock !== null) {
                $eligibleStock = $isCaddy ? $nonBatchStock * self::CADDY_SIZE : $nonBatchStock;
            }
        }

        return [
            'can_fill' => $eligibleStock >= $totalQty,
            'eligible_stock' => $eligibleStock,
            'is_caddy' => $isCaddy,
            'is_non_batch' => $isNonBatch,
            'batches' => $batches,
            'accepted_qtys' => $this->distributeStock($lines, $eligibleStock),
        ];
    }

    /**
     * Ported from cin7GetEligibleStock() — the standalone eligible-stock
     * lookup Stock Forecast's dashboard uses (a configurable
     * $minDaysToExpiry, not this class's own hardcoded MIN_DAYS_TO_EXPIRY,
     * and no PO-lines/accepted-qty distribution — that's PO Checker-only).
     * Reuses the same batch/expiry/caddy/non-batch-fallback logic as
     * checkEligibility() below rather than duplicating it; deliberately a
     * separate method rather than adding parameters to checkEligibility()
     * itself, since PO Checker depends on that method's exact current
     * signature and behavior.
     *
     * @return array{
     *     eligible_stock: ?int, ineligible_stock: ?int, is_non_batch: bool, is_caddy: bool,
     *     earliest_eligible_expiry: ?string, error: ?string,
     * }
     */
    public function eligibleStockFor(string $cin7Sku, string $asin, int $minDaysToExpiry): array
    {
        $isCaddy = in_array($asin, self::CADDY_ASINS, true);
        $cutoff = Carbon::today()->addDays($minDaysToExpiry);

        $rawBatches = $this->client->fetchBatches($cin7Sku);
        $batches = $this->collateBatches($rawBatches, $cutoff);

        if (! empty($batches)) {
            if ($isCaddy) {
                foreach ($batches as &$batch) {
                    $batch['available'] *= self::CADDY_SIZE;
                }
                unset($batch);
            }

            $eligible = 0.0;
            $ineligible = 0.0;
            $earliestEligibleExpiry = null;
            foreach ($batches as $batch) {
                if ($batch['ok']) {
                    $eligible += $batch['available'];
                    $earliestEligibleExpiry ??= $batch['expiry']->toDateString();
                } else {
                    $ineligible += $batch['available'];
                }
            }

            return [
                'eligible_stock' => (int) round($eligible),
                'ineligible_stock' => (int) round($ineligible),
                'is_non_batch' => false,
                'is_caddy' => $isCaddy,
                'earliest_eligible_expiry' => $earliestEligibleExpiry,
                'error' => null,
            ];
        }

        $nonBatchStock = $this->client->fetchNonBatchStock($cin7Sku);
        if ($nonBatchStock === null) {
            return [
                'eligible_stock' => null,
                'ineligible_stock' => null,
                'is_non_batch' => false,
                'is_caddy' => $isCaddy,
                'earliest_eligible_expiry' => null,
                'error' => 'No Cin7 match found for this SKU (no batches, no non-batch product record).',
            ];
        }

        $eligible = $isCaddy ? $nonBatchStock * self::CADDY_SIZE : $nonBatchStock;

        return [
            'eligible_stock' => (int) round($eligible),
            'ineligible_stock' => 0,
            'is_non_batch' => true,
            'is_caddy' => $isCaddy,
            'earliest_eligible_expiry' => null,
            'error' => null,
        ];
    }

    /**
     * Ported from parseExpiry() — the expiry date is everything after the
     * last -NF- in a Cin7 serial number, e.g. "7277BGA5-20-NF-04-OCT-27" =>
     * 2027-10-04.
     */
    public function parseExpiry(string $serial): ?Carbon
    {
        if (! preg_match('/-NF-(\d{2})-([A-Z]{3})-(\d{2})$/i', $serial, $m)) {
            return null;
        }
        [, $day, $mon, $yr] = $m;

        try {
            return Carbon::createFromFormat('d-M-y', "{$day}-".ucfirst(strtolower($mon))."-{$yr}");
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Ported from collateBatches() — groups raw Cin7 rows by expiry date
     * (summing available quantities), flags each group eligible if it
     * expires on/after $cutoff, sorted soonest-first (FEFO).
     *
     * @return array<int, array{batch: string, expiry: Carbon, available: float, ok: bool}>
     */
    public function collateBatches(array $rows, Carbon $cutoff): array
    {
        $byExpiry = [];

        foreach ($rows as $row) {
            $serial = $row['serialnumber'] ?? '';
            $expiry = $this->parseExpiry($serial);
            if ($expiry === null) {
                continue;
            }

            $key = $expiry->format('Y-m-d');
            if (! isset($byExpiry[$key])) {
                $batch = preg_replace('/-NF-.+$/i', '', $serial);
                $byExpiry[$key] = [
                    'batch' => $batch,
                    'expiry' => $expiry,
                    'available' => 0.0,
                    'ok' => $expiry->gte($cutoff),
                ];
            }
            $byExpiry[$key]['available'] += (float) ($row['available'] ?? 0);
        }

        ksort($byExpiry);

        return array_values($byExpiry);
    }

    /**
     * Ported from distributeStock() — proportionally distributes eligible
     * stock across PO lines by largest-remainder method, so a partial fill
     * spreads fairly across lines instead of being all-or-nothing per line.
     *
     * @param  array<int, array{requested_qty: int}>  $lines
     * @return array<int, int> accepted qty per line, same order as $lines
     */
    public function distributeStock(array $lines, float $eligibleStock): array
    {
        $totalQty = array_sum(array_column($lines, 'requested_qty'));
        if ($totalQty == 0 || $eligibleStock <= 0) {
            return array_fill(0, count($lines), 0);
        }

        $fill = min($eligibleStock, (float) $totalQty);
        $exact = array_map(fn ($l) => $l['requested_qty'] * $fill / $totalQty, $lines);
        $floored = array_map('floor', $exact);
        $fractional = array_map(fn ($e, $f) => $e - $f, $exact, $floored);
        $remainder = (int) round($fill - array_sum($floored));

        arsort($fractional);
        foreach (array_keys($fractional) as $i) {
            if ($remainder <= 0) {
                break;
            }
            $floored[$i]++;
            $remainder--;
        }

        return array_map('intval', $floored);
    }
}
