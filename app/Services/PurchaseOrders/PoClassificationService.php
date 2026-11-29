<?php

namespace App\Services\PurchaseOrders;

use App\Models\PoClassificationParams;
use App\Models\PoHolidayCalendar;
use App\Models\PoOverride;
use App\Models\VcPoLineLatest;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Deterministic PO-line classifier, ported line-for-line from the legacy
 * vcPoRunClassification()/vcPoStandardCostForLine()/vcPoIsReplenishmentDay()
 * — every threshold, the widen-then-fallback order, and the holiday-shift
 * logic are load-bearing business rules already verified against real data
 * in the legacy system, not reinvented here.
 *
 * Precedence, in order:
 *   1. discount_pct <= discount_threshold_pct  => bulk_buy
 *   2. else lead_days >= lead_days_threshold   => bulk_buy (undiscounted forward buy)
 *   3. else order date is the replenishment weekday (holiday-shift aware) => algorithmic
 *   4. else => review_queue
 *
 * Two more values ('born_to_run', 'manual_order') exist only as manual
 * overrides in po_overrides — nothing in the SP-API or Amazon's own CSV
 * export distinguishes them from a regular order (confirmed live in the
 * legacy build). A NULL override_type row means "reverted to computed".
 * Real production data also has at least one 'algorithmic' override on
 * record — override_type isn't restricted to just those two values.
 *
 * Verified against real data: run() against the full imported production
 * dataset (20,148 vc_po_lines rows, via po:import-legacy-data) reproduces
 * {"bulk_buy":3508,"algorithmic":13818,"review_queue":612} exactly,
 * matching the legacy classifier's own output on that same data —
 * confirmed manually, not repeatable in CI (needs the live legacy DB
 * connection), recorded here so the number has a written trail.
 */
class PoClassificationService
{
    public function currentParams(): PoClassificationParams
    {
        $params = PoClassificationParams::query()
            ->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if (! $params) {
            throw new RuntimeException('No classification parameters found — insert an initial row into po_classification_params first.');
        }

        return $params;
    }

    /**
     * The latest override for a PO, or null if none/reverted. Callers that
     * need "effective classification" (not just the raw computed value)
     * must layer this on top themselves — see PoCheckerController /
     * PoClassificationController for the read-time resolution pattern.
     */
    public function activeOverride(string $poNumber): ?string
    {
        return PoOverride::where('po_number', $poNumber)
            ->orderByDesc('changed_at')
            ->orderByDesc('id')
            ->value('override_type');
    }

    /**
     * A query selecting one row per po_number — its most recent override
     * (by id, not changed_at: an override row's own insert order is the
     * true "latest" even if two rows share a changed_at timestamp).
     * Centralized here rather than duplicated per caller — PoForecastService
     * builds an identical subquery inline for its own override-respecting
     * event query; both should share this one implementation.
     */
    public function latestOverridesQuery(): Builder
    {
        return DB::table('po_overrides')
            ->select('po_number', 'override_type')
            ->whereIn('id', function ($q) {
                $q->selectRaw('MAX(id)')->from('po_overrides')->groupBy('po_number');
            });
    }

    /**
     * @param  ?array<int, string>  $poNumbers  restrict to these POs, or null for every PO with any override row
     * @return array<string, ?string> po_number => latest override_type — present (possibly null, meaning "explicitly reverted to computed") only for POs that have at least one override row.
     */
    public function activeOverridesMap(?array $poNumbers = null): array
    {
        return $this->latestOverridesQuery()
            ->when($poNumbers !== null, fn ($q) => $q->whereIn('po_number', $poNumbers))
            ->pluck('override_type', 'po_number')
            ->all();
    }

    /**
     * Runs the full classifier against every current line under one
     * parameter version and upserts po_line_classification. Returns counts
     * by classification for a quick sanity check after running — pure
     * arithmetic, no API calls, safe to run as often as needed.
     *
     * @return array{bulk_buy: int, algorithmic: int, review_queue: int}
     */
    public function run(?PoClassificationParams $params = null): array
    {
        $params = $params ?? $this->currentParams();

        $holidays = PoHolidayCalendar::pluck('holiday_date')
            ->map(fn ($d) => $d->format('Y-m-d'))
            ->flip()
            ->all();

        $lines = VcPoLineLatest::orderBy('order_date')->orderBy('po_number')->orderBy('asin')->get();
        ['rows' => $rows, 'counts' => $counts] = $this->classify($lines, $params, $holidays);

        // Batched upserts (500 rows/statement) — the legacy build hit a
        // real remote-DB timeout doing this per-row at this row count
        // (17,000+ lines); don't repeat it.
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('po_line_classification')->upsert(
                $chunk,
                ['po_number', 'asin', 'parameter_version_id'],
                ['discount_pct', 'lead_days', 'order_weekday', 'standard_cost_used', 'standard_cost_confidence', 'line_classification', 'computed_at']
            );
        }

        return $counts;
    }

    /**
     * The classifier itself, with no database writes: one row per line.
     * run() stores the rows; compare:purchase-orders runs it on the old
     * app's own lines to prove the port gives the same answers.
     *
     * @param  iterable<object>  $lines  latest PO lines with Carbon order_date and window_start
     * @param  array<string, mixed>  $holidays  'Y-m-d' => anything
     * @return array{rows: list<array<string, mixed>>, counts: array{bulk_buy: int, algorithmic: int, review_queue: int}}
     */
    public function classify(iterable $lines, PoClassificationParams $params, array $holidays): array
    {
        // Pre-bucket the "clean" population (replenishment-weekday +
        // short-lead + known cost) per ASIN, sorted by order_date — reused
        // by every standardCostForLine() call rather than re-filtering the
        // full line set per line.
        $cleanByAsin = [];
        foreach ($lines as $line) {
            $leadDays = $this->leadDays($line->order_date, $line->window_start);
            $isReplDay = $this->isReplenishmentDay($line->order_date, $params->replenishment_weekday, $holidays);
            if ($isReplDay && $leadDays < $params->lead_days_threshold && $line->cost !== null) {
                $cleanByAsin[$line->asin][] = $line;
            }
        }
        foreach ($cleanByAsin as &$asinLines) {
            usort($asinLines, fn ($a, $b) => $a->order_date <=> $b->order_date);
        }
        unset($asinLines);

        $counts = ['bulk_buy' => 0, 'algorithmic' => 0, 'review_queue' => 0];
        $rows = [];
        $now = now();

        foreach ($lines as $line) {
            $orderDate = $line->order_date;
            $leadDays = $this->leadDays($orderDate, $line->window_start);
            $weekday = $orderDate->format('l');

            $standardCost = $this->standardCostForLine($cleanByAsin, $line->asin, $orderDate, $params->standard_cost_window_days, $params->standard_cost_min_lines);

            $discountPct = ($standardCost['cost'] !== null && $standardCost['cost'] > 0 && $line->cost !== null)
                ? round((((float) $line->cost / $standardCost['cost']) - 1) * 100, 3)
                : null;

            if ($discountPct !== null && $discountPct <= (float) $params->discount_threshold_pct) {
                $classification = 'bulk_buy';
            } elseif ($leadDays >= $params->lead_days_threshold) {
                $classification = 'bulk_buy';
            } elseif ($this->isReplenishmentDay($orderDate, $params->replenishment_weekday, $holidays)) {
                $classification = 'algorithmic';
            } else {
                $classification = 'review_queue';
            }
            $counts[$classification]++;

            $rows[] = [
                'po_number' => $line->po_number,
                'asin' => $line->asin,
                'parameter_version_id' => $params->id,
                'discount_pct' => $discountPct,
                'lead_days' => $leadDays,
                'order_weekday' => $weekday,
                'standard_cost_used' => $standardCost['cost'],
                'standard_cost_confidence' => $standardCost['confidence'],
                'line_classification' => $classification,
                'computed_at' => $now,
            ];
        }

        return ['rows' => $rows, 'counts' => $counts];
    }

    /**
     * PO-level rollup: bulk_buy if any line is bulk_buy; else review if any
     * line is in the review queue; else algorithmic. Appendix B.2: the old
     * rollup had no review outcome, so review-queue POs counted as algorithmic.
     *
     * @return array<string, string> po_number => bulk_buy | review | algorithmic
     */
    public function rollupType(int $parameterVersionId): array
    {
        return DB::table('po_line_classification')
            ->selectRaw("po_number, MAX(CASE WHEN line_classification = 'bulk_buy' THEN 1 ELSE 0 END) AS has_bulk_buy, MAX(CASE WHEN line_classification = 'review_queue' THEN 1 ELSE 0 END) AS has_review")
            ->where('parameter_version_id', $parameterVersionId)
            ->groupBy('po_number')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->po_number => self::poType((bool) $row->has_bulk_buy, (bool) $row->has_review)])
            ->all();
    }

    /** One PO's computed type from its lines (B.2: review, not algorithmic, when a line needs review). */
    public static function poType(bool $hasBulkBuy, bool $hasReview): string
    {
        return $hasBulkBuy ? 'bulk_buy' : ($hasReview ? 'review' : 'algorithmic');
    }

    private function leadDays(Carbon $orderDate, ?Carbon $windowStart): int
    {
        if ($windowStart === null) {
            return 0;
        }

        return (int) $orderDate->diffInDays($windowStart, true);
    }

    /**
     * Ported from vcPoIsReplenishmentDay() — finds the configured
     * replenishment weekday (a full name, e.g. 'Monday' — matches how it's
     * stored in po_classification_params.replenishment_weekday) within
     * $date's own week, then shifts forward past any holiday (e.g. a
     * Monday statutory holiday pushes the cycle to Tuesday), and checks
     * whether $date matches that effective day.
     *
     * @param  array<string, bool>  $holidays  date string ('Y-m-d') => true
     */
    public function isReplenishmentDay(Carbon $date, string $replenishmentWeekday, array $holidays): bool
    {
        $weekdayMap = ['Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7];
        $targetDow = $weekdayMap[$replenishmentWeekday] ?? 1;

        $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY);
        $replenishmentDate = $weekStart->copy()->addDays($targetDow - 1);

        $effectiveDate = $replenishmentDate->copy();
        while (isset($holidays[$effectiveDate->format('Y-m-d')])) {
            $effectiveDate->addDay();
        }

        return $date->format('Y-m-d') === $effectiveDate->format('Y-m-d');
    }

    /**
     * Ported from vcPoStandardCostForLine() — median cost across an ASIN's
     * "clean" (replenishment-day, short-lead, known-cost) lines in a
     * trailing window ending on $asOfDate, widening the window (1x, 2x,
     * 4x, 8x) before falling back to that ASIN's entire clean history.
     * Confidence is 'low' whenever the window had to widen past its
     * configured size (or there still weren't enough lines even at full
     * history) — 'normal' only when the base window already had enough.
     *
     * @return array{cost: ?float, confidence: string}
     */
    private function standardCostForLine(array $cleanByAsin, string $asin, Carbon $asOfDate, int $windowDays, int $minLines): array
    {
        $lines = $cleanByAsin[$asin] ?? [];
        if (empty($lines)) {
            return ['cost' => null, 'confidence' => 'low'];
        }

        foreach ([$windowDays, $windowDays * 2, $windowDays * 4, $windowDays * 8, null] as $w) {
            $windowStart = $w !== null ? $asOfDate->copy()->subDays($w) : null;
            $candidates = array_values(array_filter($lines, function ($l) use ($windowStart, $asOfDate) {
                return ($windowStart === null || $l->order_date->gte($windowStart)) && $l->order_date->lte($asOfDate);
            }));

            if (count($candidates) >= $minLines) {
                $costs = array_map(fn ($l) => (float) $l->cost, $candidates);
                sort($costs);

                return ['cost' => $this->median($costs), 'confidence' => ($w === null || $w > $windowDays) ? 'low' : 'normal'];
            }
        }

        $costs = array_map(fn ($l) => (float) $l->cost, $lines);
        sort($costs);

        return ['cost' => $this->median($costs), 'confidence' => 'low'];
    }

    private function median(array $sortedValues): ?float
    {
        $n = count($sortedValues);
        if ($n === 0) {
            return null;
        }

        $mid = intdiv($n, 2);

        return $n % 2 === 0 ? ($sortedValues[$mid - 1] + $sortedValues[$mid]) / 2 : $sortedValues[$mid];
    }
}
