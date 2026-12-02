<?php

namespace Tests\Feature\ControlCentre;

use App\Deductions\RemittanceStore;
use App\Incidents\Engine;
use App\Models\Incident;
use App\Models\RemittanceLine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The deduction anomaly rule (Phase 4, batch 2; spec 11.1's tenth type) and
 * the data reliability rule's check on the Deductions Tracker's pulls.
 * Today is 2026-12-02. Every value is invented.
 */
class DeductionAnomalyRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-02 12:00:00');
    }

    private function pay(string $date, array $lines): void
    {
        app(RemittanceStore::class)->save(['source_key' => 'api:'.$date, 'source' => 'api', 'unique_payment_id' => $date, 'payment_date' => $date, 'remittance_status' => 'SUCCESSFUL'],
            array_map(fn ($l) => ['invoice_number' => $l[0].'-'.$date, 'amount' => $l[1], 'description' => $l[2]], $lines));
    }

    /** Aug to Oct: 1% shortages and 3% co-op on $10,000 a month. November: shortages jump to 4%. */
    private function history(): void
    {
        foreach (['2026-08-15', '2026-09-15', '2026-10-15', '2026-11-15'] as $date) {
            $this->pay($date, [['INV', 10000, 'Invoice'], ['SCR', -100, 'Shortage claim'], ['CO', -300, 'Co-op accrual']]);
        }
        $this->pay('2026-11-05', [['SCR', -300, 'Shortage claim']]);
    }

    public function test_a_month_far_above_its_usual_rate_and_shortages_nobody_disputed_are_one_incident(): void
    {
        $this->history();
        RemittanceLine::where('invoice_number', 'SCR-2026-09-15')->update(['dispute_status' => 'disputed']);

        $result = app(Engine::class)->run(CarbonImmutable::parse('2026-12-02'));

        $this->assertSame('ok', $result['rules']['deduction_anomaly']['status']);
        $incident = Incident::where('subject_key', 'subject:deductions:shortage')->sole();
        $this->assertSame(0, Incident::where('subject_key', 'subject:deductions:co-op')->count(), 'co-op stayed at its usual rate');
        $signals = $incident->signals->keyBy('signal_key');
        $this->assertSame(['deductions:shortage:jump:2026-11', 'deductions:shortage:undisputed'], $signals->keys()->sort()->values()->all());

        $jump = $signals['deductions:shortage:jump:2026-11'];
        $this->assertEqualsWithDelta(4.0, $jump->evidence_json['rate_pct'], 0.001);
        $this->assertEqualsWithDelta(1.0, $jump->evidence_json['baseline_pct'], 0.001);
        $this->assertEqualsWithDelta(300, $jump->realized_loss, 0.01);

        // Oct 15 is past the 30-day window (realized), Nov 5 inside it (recoverable), Nov 15 too recent, Sep 15 disputed.
        $clock = $signals['deductions:shortage:undisputed'];
        $this->assertSame([2, 1, 1], [$clock->evidence_json['lines'], $clock->evidence_json['inside_window'], $clock->evidence_json['past_window']]);
        $this->assertEqualsWithDelta(300, $clock->weighted_exposure, 0.01);
        $this->assertEqualsWithDelta(100, $clock->realized_loss, 0.01);
        $this->assertStringContainsString('closes around Dec 5', $clock->summary);
        $this->assertTrue($incident->in_shadow, 'a new rule starts in shadow');
    }

    public function test_too_little_history_or_a_small_amount_finds_nothing(): void
    {
        $this->pay('2026-10-15', [['INV', 10000, 'Invoice'], ['SCR', -100, 'Shortage claim']]);
        $this->pay('2026-11-15', [['INV', 10000, 'Invoice'], ['SCR', -400, 'Shortage claim']]);
        $this->pay('2026-11-01', [['SCR', -40, 'Shortage claim']]);
        RemittanceLine::where('invoice_number', 'SCR-2026-10-15')->update(['dispute_status' => 'won']);

        app(Engine::class)->run(CarbonImmutable::parse('2026-12-02'));

        $this->assertSame(0, Incident::count(), 'one earlier month is no baseline, and $40 undisputed is under the minimum');
    }

    public function test_a_deductions_pull_with_no_good_run_for_three_days_is_a_feed_incident(): void
    {
        DB::table('finance_pulls')->insert([
            ['kind' => 'remittances', 'status' => 'ok', 'started_at' => '2026-11-28 08:40:00', 'finished_at' => '2026-11-28 08:41:00', 'error' => null],
            ['kind' => 'remittances', 'status' => 'failed', 'started_at' => '2026-12-02 08:40:00', 'finished_at' => '2026-12-02 08:40:05', 'error' => 'Amazon answered HTTP 403.'],
            ['kind' => 'promotions', 'status' => 'ok', 'started_at' => '2026-12-02 08:00:00', 'finished_at' => '2026-12-02 08:20:00', 'error' => null],
        ]);

        app(Engine::class)->run(CarbonImmutable::parse('2026-12-02'));

        $incident = Incident::where('subject_key', 'subject:feed:finance:remittances')->sole();
        $signal = $incident->signals->sole();
        $this->assertSame('data_reliability@2', $signal->rule_version);
        $this->assertStringContainsString('Last error: Amazon answered HTTP 403.', $signal->summary);
        $this->assertSame(0, Incident::where('subject_key', 'subject:feed:finance:promotions')->count());
    }
}
