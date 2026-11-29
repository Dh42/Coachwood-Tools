<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\PoOverride;
use App\Services\PurchaseOrders\PoClassificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Review/override UI over the cron-computed PO classifier (po:classify,
 * see PoClassificationService::run() — always run via CLI/Scheduler, never
 * triggered from this page, so parameter-version stamping stays
 * unambiguous). Two real PO types — born_to_run/manual_order — have no
 * field anywhere that distinguishes them from a regular PO (confirmed in
 * PoClassificationService's own docblock), so they only ever exist as
 * manual overrides set here; the deterministic classifier can never
 * produce them.
 */
class PoClassificationController extends Controller
{
    public function __construct(protected PoClassificationService $classifier) {}

    public function index(Request $request): View|Response
    {
        $params = $this->classifier->currentParams();

        if ($request->boolean('ajax') && $request->filled('po')) {
            return response()->view('tools.po-classification._po-detail', $this->poDetail((string) $request->string('po'), $params->id));
        }

        $poList = $this->buildPoList($params->id);

        return view('tools.po-classification.index', [
            'params' => $params,
            'poList' => $poList,
            'statusCounts' => [
                'all' => count($poList),
                'bulk_buy' => count(array_filter($poList, fn ($r) => $r['effective_type'] === 'bulk_buy')),
                'algorithmic' => count(array_filter($poList, fn ($r) => $r['effective_type'] === 'algorithmic')),
                'review' => count(array_filter($poList, fn ($r) => $r['effective_type'] === 'review')),
                'born_to_run' => count(array_filter($poList, fn ($r) => $r['effective_type'] === 'born_to_run')),
                'manual_order' => count(array_filter($poList, fn ($r) => $r['effective_type'] === 'manual_order')),
                'needs_review' => count(array_filter($poList, fn ($r) => $r['needs_review'])),
            ],
        ]);
    }

    public function setOverride(Request $request): JsonResponse
    {
        $request->validate([
            'po_number' => ['required', 'string'],
            'override_type' => ['nullable', 'in:bulk_buy,algorithmic,born_to_run,manual_order'],
            'reason' => ['required', 'string'],
        ]);

        PoOverride::create([
            'po_number' => $request->input('po_number'),
            'override_type' => $request->input('override_type') ?: null,
            'reason' => $request->input('reason'),
            'changed_by' => $request->user()->id,
            'changed_at' => now(),
        ]);

        $params = $this->classifier->currentParams();

        return response()->json([
            'po_number' => $request->input('po_number'),
            'html' => view('tools.po-classification._po-detail', $this->poDetail((string) $request->input('po_number'), $params->id))->render(),
        ]);
    }

    private function poDetail(string $poNumber, int $paramVersionId): array
    {
        $lines = DB::table('amazon_po_lines_latest as l')
            ->join('po_line_classification as lc', function ($j) use ($paramVersionId) {
                $j->on('l.po_number', '=', 'lc.po_number')
                    ->on('l.asin', '=', 'lc.asin')
                    ->where('lc.parameter_version_id', $paramVersionId);
            })
            ->where('l.po_number', $poNumber)
            ->select('l.asin', 'l.sku', 'l.product_name', 'l.order_date', 'l.window_start', 'l.cost',
                'lc.lead_days', 'lc.order_weekday', 'lc.discount_pct', 'lc.standard_cost_used', 'lc.standard_cost_confidence', 'lc.line_classification')
            ->orderBy('l.asin')
            ->get();

        $history = PoOverride::where('po_number', $poNumber)
            ->with('changedByUser')
            ->orderByDesc('changed_at')
            ->orderByDesc('id')
            ->get();

        $computedType = PoClassificationService::poType($lines->contains('line_classification', 'bulk_buy'), $lines->contains('line_classification', 'review_queue'));
        $activeOverride = $this->classifier->activeOverride($poNumber);

        return [
            'poNumber' => $poNumber,
            'lines' => $lines,
            'history' => $history,
            'computedType' => $computedType,
            'activeOverride' => $activeOverride,
            'effectiveType' => $activeOverride ?? $computedType,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function buildPoList(int $paramVersionId): array
    {
        $rows = DB::table('po_line_classification as lc')
            ->join('amazon_po_lines_latest as l', function ($j) {
                $j->on('l.po_number', '=', 'lc.po_number')->on('l.asin', '=', 'lc.asin');
            })
            ->where('lc.parameter_version_id', $paramVersionId)
            ->selectRaw('
                lc.po_number,
                MIN(l.order_date) as order_date,
                COUNT(*) as line_count,
                SUM(l.requested_quantity) as total_units,
                MIN(lc.lead_days) as min_lead_days,
                MAX(lc.lead_days) as max_lead_days,
                SUM(CASE WHEN lc.line_classification = \'bulk_buy\' THEN 1 ELSE 0 END) as bulk_buy_lines,
                SUM(CASE WHEN lc.line_classification = \'review_queue\' THEN 1 ELSE 0 END) as review_lines
            ')
            ->groupBy('lc.po_number')
            ->orderByDesc('order_date')
            ->get();

        $overrides = $this->classifier->activeOverridesMap();

        return $rows->map(function ($row) use ($overrides) {
            $computedType = PoClassificationService::poType($row->bulk_buy_lines > 0, $row->review_lines > 0);
            $hasOverrideRow = array_key_exists($row->po_number, $overrides);
            $effectiveType = $hasOverrideRow ? ($overrides[$row->po_number] ?? $computedType) : $computedType;

            return [
                'po_number' => $row->po_number,
                'order_date' => $row->order_date,
                'line_count' => $row->line_count,
                'total_units' => $row->total_units,
                'min_lead_days' => $row->min_lead_days,
                'max_lead_days' => $row->max_lead_days,
                'computed_type' => $computedType,
                'effective_type' => $effectiveType,
                'is_overridden' => $hasOverrideRow,
                // Legacy bug this preserves the fix for: originally just
                // `review_lines > 0`, so a PO stayed flagged forever even
                // after being resolved by an override — must also require
                // no override row exists yet (any override, even an
                // explicit revert-to-computed one, counts as "reviewed").
                'needs_review' => $row->review_lines > 0 && ! $hasOverrideRow,
            ];
        })->all();
    }
}
