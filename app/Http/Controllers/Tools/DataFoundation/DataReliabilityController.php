<?php

namespace App\Http\Controllers\Tools\DataFoundation;

use App\Amazon\Ingestion\IngestionPipeline;
use App\Amazon\Ingestion\SourceRegistry;
use App\Http\Controllers\Controller;
use App\Legacy\AmazonDataComparison;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

/**
 * Data Reliability (spec 12.4): a view over the ingestion ledger. Each
 * feed's last good period and freshness, quarantined periods, failed
 * requests, restatements, the old app match (Phase 1 gate), scanner health
 * and the capability registry. Read-only, except an admin releasing a
 * quarantined period. Nothing here calls Amazon.
 */
class DataReliabilityController extends Controller
{
    public function index(): View
    {
        $families = collect(SourceRegistry::FAMILY_LABELS)->map(function (string $label, string $family) {
            $lastPublished = DB::table('amazon_ingestion_coverage')->where('metric_family', $family)->whereNotNull('published_at')->orderByDesc('period_end')->orderByDesc('id')->first();
            $lastPull = DB::table('amazon_ingestion_coverage')->join('amazon_report_requests', 'amazon_report_requests.id', '=', 'amazon_ingestion_coverage.request_id')
                ->where('metric_family', $family)->where('source_system', '!=', 'legacy_import')->max('amazon_report_requests.completed_at');
            $lastGoodPull = DB::table('amazon_ingestion_coverage')->join('amazon_report_requests', 'amazon_report_requests.id', '=', 'amazon_ingestion_coverage.request_id')
                ->where('metric_family', $family)->where('source_system', '!=', 'legacy_import')->whereNotNull('published_at')->max('amazon_report_requests.completed_at');
            $since = CarbonImmutable::today()->subDays(30)->format('Y-m-d');
            $recent = DB::table('amazon_ingestion_coverage')->where('metric_family', $family)->where('validated_at', '>=', $since)
                ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
            $cadence = SourceRegistry::CADENCE_HOURS[$family] ?? 26;
            $fresh = $lastGoodPull !== null && CarbonImmutable::parse($lastGoodPull)->gt(now()->subHours($cadence));

            return (object) [
                'family' => $family,
                'label' => $label,
                'last_period' => $lastPublished?->period_end,
                'last_status' => $lastPublished?->status,
                'last_pull' => $lastPull,
                'last_good_pull' => $lastGoodPull,
                'cadence_hours' => $cadence,
                'state' => $lastGoodPull === null ? 'never' : ($fresh ? 'fresh' : 'stale'),
                'missing_30d' => (int) ($recent['missing'] ?? 0),
                'quarantined_30d' => (int) ($recent['quarantined'] ?? 0),
            ];
        })->values();

        // Quarantined periods no later pull has replaced.
        $quarantined = DB::table('amazon_ingestion_coverage as c')->join('amazon_report_requests as r', 'r.id', '=', 'c.request_id')
            ->where('c.status', 'quarantined')
            ->whereNotExists(fn ($q) => $q->from('amazon_ingestion_coverage as later')->whereColumn('later.metric_family', 'c.metric_family')
                ->whereColumn('later.period_start', 'c.period_start')->whereColumn('later.id', '>', 'c.id')->whereNotNull('later.published_at'))
            ->orderByDesc('c.id')->limit(50)->get(['c.*', 'r.source_key']);

        $failures = DB::table('amazon_report_requests')->whereIn('status', ['failed', 'empty'])->orderByDesc('id')->limit(20)->get();
        $revisions = DB::table('amazon_fact_revisions')->orderByDesc('id')->limit(50)->get();
        $revisionCount = DB::table('amazon_fact_revisions')->where('detected_at', '>=', now()->subDays(7))->count();

        $days = collect(range(13, 0))->map(fn ($i) => CarbonImmutable::today()->subDays($i)->format('Y-m-d'));
        $gateRuns = DB::table('amazon_reconciliation_runs')->where('run_date', '>=', $days->first())->get()
            ->groupBy('family')->map(fn ($rows) => $rows->keyBy(fn ($r) => substr((string) $r->run_date, 0, 10)));

        return view('tools.data-reliability.index', [
            'families' => $families,
            'quarantined' => $quarantined,
            'failures' => $failures,
            'revisions' => $revisions,
            'revisionCount' => $revisionCount,
            'gateFamilies' => AmazonDataComparison::FAMILIES,
            'gateDays' => $days,
            'gateRuns' => $gateRuns,
            'streaks' => AmazonDataComparison::streaks(),
            'scanRuns' => DB::table('scan_runs')->orderByDesc('run_date')->orderByDesc('id')->limit(6)->get(),
            'capabilities' => DB::table('amazon_capabilities')->orderBy('key')->get(),
            'labels' => SourceRegistry::FAMILY_LABELS,
            'lastActivity' => DB::table('amazon_report_requests')->max('completed_at'),
        ]);
    }

    public function release(Request $request, int $coverage, IngestionPipeline $pipeline): RedirectResponse
    {
        abort_unless($request->user()->hasRole('admin'), 403);

        try {
            $pipeline->release($coverage, $request->user()->id);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
        activity()->causedBy($request->user())->withProperties(['coverage_id' => $coverage])->log('Released a quarantined Amazon data period');

        return back()->with('status', __('Published.'));
    }
}
