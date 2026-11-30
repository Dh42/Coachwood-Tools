<?php

namespace App\Http\Controllers\Tools\AmazonSalesTracking;

use App\Http\Controllers\Controller;
use App\Models\ProductGroup;
use App\Models\ProductGroupDimension;
use App\Services\AmazonSalesTracking\SalesAggregationService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The four reporting screens (group trend, dimension breakdown, movers,
 * cross-tab) as one controller with a `?tab=` dispatch — mirrors
 * GeoSalesController's own established shape for this app (single index
 * action, a match() picking which tab's view-data method runs, one shared
 * Blade shell including a per-tab partial) rather than four separate
 * controllers for what is, in every real sense, one screen with four
 * views on it.
 */
class ReportController extends Controller
{
    private const TABS = ['movers', 'trend', 'dimension-breakdown', 'cross-tab'];

    private const METRICS = ['units', 'shipped_cogs', 'ordered_revenue'];

    private const PERIOD_TYPES = ['week', 'month'];

    public function __construct(protected SalesAggregationService $service) {}

    public function index(Request $request): View
    {
        $tab = in_array($request->string('tab', 'movers')->value(), self::TABS, true)
            ? $request->string('tab', 'movers')->value() : 'movers';
        $metric = in_array($request->string('metric', 'units')->value(), self::METRICS, true)
            ? $request->string('metric', 'units')->value() : 'units';
        $periodType = in_array($request->string('period', 'week')->value(), self::PERIOD_TYPES, true)
            ? $request->string('period', 'week')->value() : 'week';

        $dimensions = ProductGroupDimension::where('slug', '!=', 'tags')->orderBy('sort_order')->get();

        return view('tools.amazon-sales-tracking.index', array_merge(
            ['tab' => $tab, 'metric' => $metric, 'periodType' => $periodType, 'dimensions' => $dimensions],
            match ($tab) {
                'trend' => $this->trendData($request, $metric, $periodType, $dimensions),
                'dimension-breakdown' => $this->dimensionBreakdownData($request, $metric, $periodType, $dimensions),
                'cross-tab' => $this->crossTabData($request, $metric, $periodType, $dimensions),
                default => $this->moversData($request, $metric, $periodType, $dimensions),
            }
        ));
    }

    private function moversData(Request $request, string $metric, string $periodType, $dimensions): array
    {
        $dimensionSlug = $request->string('dimension')->value() ?: null;
        $dimension = $dimensionSlug !== null ? $dimensions->firstWhere('slug', $dimensionSlug) : null;

        return [
            'moversDimension' => $dimension,
            'movers' => $this->service->movers($metric, $periodType, $dimension),
        ];
    }

    private function trendData(Request $request, string $metric, string $periodType, $dimensions): array
    {
        $groupId = $request->integer('group') ?: null;
        $group = $groupId !== null ? ProductGroup::find($groupId) : null;

        if ($group === null) {
            return ['trendGroup' => null, 'trend' => null, 'trendMembers' => [], 'allGroups' => ProductGroup::orderBy('name')->get()];
        }

        return [
            'trendGroup' => $group,
            'trend' => $this->service->groupTrend($group, $metric, $periodType),
            'trendMembers' => $this->service->groupMemberBreakdown($group, $metric, $periodType),
            'allGroups' => ProductGroup::orderBy('name')->get(),
        ];
    }

    private function dimensionBreakdownData(Request $request, string $metric, string $periodType, $dimensions): array
    {
        $dimensionSlug = $request->string('dimension')->value() ?: ($dimensions->first()->slug ?? null);
        $dimension = $dimensions->firstWhere('slug', $dimensionSlug);

        return [
            'breakdownDimension' => $dimension,
            'breakdown' => $dimension !== null ? $this->service->dimensionBreakdown($dimension, $metric, $periodType) : [],
            'breakdownTrend' => $dimension !== null ? $this->service->dimensionTrend($dimension, $metric, $periodType) : null,
            'indexed' => $request->boolean('indexed'),
        ];
    }

    private function crossTabData(Request $request, string $metric, string $periodType, $dimensions): array
    {
        $rowSlug = $request->string('row_dimension')->value() ?: 'flavour';
        $colSlug = $request->string('col_dimension')->value() ?: 'format';
        $rowDimension = $dimensions->firstWhere('slug', $rowSlug);
        $colDimension = $dimensions->firstWhere('slug', $colSlug);

        return [
            'crossTabRowDimension' => $rowDimension,
            'crossTabColDimension' => $colDimension,
            'crossTab' => ($rowDimension !== null && $colDimension !== null)
                ? $this->service->crossTab($rowDimension, $colDimension, $metric, $periodType)
                : null,
        ];
    }
}
