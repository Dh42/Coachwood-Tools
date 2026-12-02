<?php

namespace App\Incidents\Rules;

use App\Amazon\Ingestion\SourceRegistry;
use App\Incidents\Context;
use App\Incidents\Signal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Data reliability (spec 11.1), from the same ledger as the Data Reliability
 * page:
 * - an Amazon feed whose last good pull is older than its cadence plus
 *   feed_grace_hours (a feed never pulled live isn't flagged: the page lists
 *   those);
 * - quarantined periods no later pull has replaced;
 * - the latest Amazon.ca scan stopped on suspected blocking, or hasn't
 *   finished in a day;
 * - (version 2) the Deductions Tracker's pulls: payments, promotions or
 *   coupons with no good pull for a day plus feed_grace_hours (a pull that
 *   has never succeeded isn't flagged).
 *
 * There's no money figure: what's at risk is every decision that reads the
 * feed, and those figures are marked unverified (low evidence quality). It
 * fires even while sales are incomplete; that is what it reports.
 */
final class DataReliabilityRule implements Rule
{
    public const FINANCE_PULLS = ['remittances' => 'Amazon payments (deductions:pull)', 'promotions' => 'Promotion report (promotions:pull)', 'coupons' => 'Coupon report (promotions:pull)'];

    public function key(): string
    {
        return 'data_reliability';
    }

    public function label(): string
    {
        return 'Data reliability';
    }

    public function version(): string
    {
        return 'data_reliability@2';
    }

    public function needsCompleteSales(): bool
    {
        return false;
    }

    public function evaluate(Context $context): array
    {
        $now = $context->today->endOfDay()->min(CarbonImmutable::now());
        $signals = [];
        foreach (SourceRegistry::FAMILY_LABELS as $family => $label) {
            $lastGood = DB::table('amazon_ingestion_coverage')->join('amazon_report_requests', 'amazon_report_requests.id', '=', 'amazon_ingestion_coverage.request_id')
                ->where('metric_family', $family)->where('source_system', '!=', 'legacy_import')->whereNotNull('published_at')->max('amazon_report_requests.completed_at');
            $cadence = SourceRegistry::CADENCE_HOURS[$family] ?? 26;
            if ($lastGood !== null && CarbonImmutable::parse($lastGood)->lt($now->subHours($cadence + $context->params->feed_grace_hours))) {
                $signals[] = $this->signal($family, 'overdue', sprintf('%s: no good pull since %s (expected every %d hours).', $label, CarbonImmutable::parse($lastGood)->format('M j H:i'), $cadence),
                    ['family' => $family, 'last_good_pull' => $lastGood, 'cadence_hours' => $cadence, 'grace_hours' => $context->params->feed_grace_hours], 0.7);
            }

            $quarantined = DB::table('amazon_ingestion_coverage as c')->where('c.metric_family', $family)->where('c.status', 'quarantined')
                ->whereNotExists(fn ($q) => $q->from('amazon_ingestion_coverage as later')->whereColumn('later.metric_family', 'c.metric_family')
                    ->whereColumn('later.period_start', 'c.period_start')->whereColumn('later.id', '>', 'c.id')->whereNotNull('later.published_at'))
                ->orderBy('c.period_start')->get(['c.id', 'c.period_start', 'c.period_end']);
            if ($quarantined->isNotEmpty()) {
                $signals[] = $this->signal($family, 'quarantined', sprintf('%s: %d quarantined period(s), from %s.', $label, $quarantined->count(), substr((string) $quarantined->first()->period_start, 0, 10)),
                    ['family' => $family, 'periods' => $quarantined->take(20)->map(fn ($q) => ['coverage_id' => $q->id, 'start' => $q->period_start, 'end' => $q->period_end])->all()], 0.6);
            }
        }

        foreach (self::FINANCE_PULLS as $kind => $label) {
            $lastGood = DB::table('finance_pulls')->where('kind', $kind)->whereIn('status', ['ok', 'empty'])->max('finished_at');
            if ($lastGood !== null && CarbonImmutable::parse($lastGood)->lt($now->subHours(26 + $context->params->feed_grace_hours))) {
                $latest = DB::table('finance_pulls')->where('kind', $kind)->orderByDesc('id')->first();
                $signals[] = new Signal(
                    type: $this->key(), key: 'feed:finance:'.$kind.':overdue', asin: null, subject: 'feed:finance:'.$kind,
                    summary: sprintf('%s: no good pull since %s (expected daily).', $label, CarbonImmutable::parse($lastGood)->format('M j H:i')).($latest?->error ? ' Last error: '.$latest->error : ''),
                    evidence: ['kind' => $kind, 'last_good_pull' => $lastGood, 'latest_status' => $latest?->status, 'latest_error' => $latest?->error, 'grace_hours' => $context->params->feed_grace_hours],
                    urgency: 0.5, quality: 0.5, irreversibility: 0.3, sourceTable: 'finance_pulls', sourceId: $latest !== null ? (int) $latest->id : null,
                );
            }
        }

        $scan = DB::table('scan_runs')->orderByDesc('run_date')->orderByDesc('id')->first();
        if ($scan !== null) {
            $stalled = $scan->status !== 'complete' && $scan->started_at !== null && CarbonImmutable::parse($scan->started_at)->lt($now->subDay());
            if ($scan->status === 'throttled' || $stalled) {
                $signals[] = new Signal(
                    type: $this->key(), key: 'scan:'.$scan->id, asin: null, subject: 'amazon.ca scan',
                    summary: sprintf('The Amazon.ca scan of %s %s.', substr((string) $scan->run_date, 0, 10), $scan->status === 'throttled' ? 'stopped on suspected blocking' : 'hasn\'t finished in a day')
                        .($scan->note ? ' '.$scan->note : ''),
                    evidence: ['scan_run_id' => $scan->id, 'status' => $scan->status, 'done' => $scan->done_items, 'total' => $scan->total_items, 'consecutive_blocks' => $scan->consecutive_blocks, 'note' => $scan->note],
                    urgency: 0.7, quality: 0.5, irreversibility: 0.4, sourceTable: 'scan_runs', sourceId: (int) $scan->id,
                );
            }
        }

        return $signals;
    }

    /** @param  array<string, mixed>  $evidence */
    private function signal(string $family, string $what, string $summary, array $evidence, float $urgency): Signal
    {
        return new Signal(
            type: $this->key(), key: 'feed:'.$family.':'.$what, asin: null, subject: 'feed:'.$family, summary: $summary, evidence: $evidence,
            urgency: $urgency, quality: 0.5, irreversibility: 0.4, sourceTable: 'amazon_ingestion_coverage',
        );
    }
}
