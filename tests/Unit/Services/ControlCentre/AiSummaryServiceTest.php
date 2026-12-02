<?php

namespace Tests\Unit\Services\ControlCentre;

use App\Models\ControlCentreAiSummary;
use App\Models\Product;
use App\Services\ControlCentre\AiSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** No real Anthropic call happens anywhere in this file — always mocked. */
/** Ported from the old app's VcBirdseyeAiSummaryServiceTest. */
class AiSummaryServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.api_key' => 'test-key', 'services.anthropic.base_url' => 'https://api.anthropic.test', 'services.anthropic.model' => 'test-model']);
    }

    private function card(array $overrides = []): array
    {
        return array_merge([
            'product' => Product::make(['asin' => 'B1TEST', 'sku' => 'SKU', 'title' => 'Test Product', 'cogs' => 5.0]),
            'flags' => [],
            'stock_risk' => null,
            'realized_price' => null,
            'traffic' => null,
            'listing_audit' => null,
            'replenishment' => null,
            'cdq' => null,
            'sentiment' => null,
            'revenue_30d' => 100.0,
            'open_po_units' => 0,
            'province_sales' => [],
            'forecasts' => [],
        ], $overrides);
    }

    private function textResponse(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]]];
    }

    public function test_generates_and_stores_a_summary(): void
    {
        Http::fake(['api.anthropic.test/*' => Http::response($this->textResponse('This product is doing fine overall.'))]);

        $result = (new AiSummaryService)->generateForCards([$this->card()]);

        $this->assertSame(['generated' => 1, 'skipped' => 0, 'failed' => [], 'failure_reasons' => []], $result);
        $this->assertDatabaseHas('control_centre_ai_summaries', ['asin' => 'B1TEST', 'summary' => 'This product is doing fine overall.']);
    }

    public function test_second_run_with_unchanged_data_is_skipped_not_recalled(): void
    {
        Http::fake(['api.anthropic.test/*' => Http::response($this->textResponse('Summary text.'))]);
        $service = new AiSummaryService;

        $service->generateForCards([$this->card()]);
        $result = $service->generateForCards([$this->card()]);

        $this->assertSame(['generated' => 0, 'skipped' => 1, 'failed' => [], 'failure_reasons' => []], $result);
        Http::assertSentCount(1);
    }

    public function test_changed_data_triggers_a_fresh_call_and_overwrites_the_summary(): void
    {
        Http::fake(['api.anthropic.test/*' => Http::sequence()
            ->push($this->textResponse('Old summary.'))
            ->push($this->textResponse('New summary reflecting the change.'))]);
        $service = new AiSummaryService;

        $service->generateForCards([$this->card()]);
        $service->generateForCards([$this->card(['revenue_30d' => 999.0])]);

        $this->assertSame(1, ControlCentreAiSummary::count());
        $this->assertDatabaseHas('control_centre_ai_summaries', ['asin' => 'B1TEST', 'summary' => 'New summary reflecting the change.']);
    }

    public function test_a_failed_call_keeps_the_previous_summary_in_place(): void
    {
        Http::fake(['api.anthropic.test/*' => Http::sequence()
            ->push($this->textResponse('Good summary.'))
            ->push(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'boom']], 500)]);
        $service = new AiSummaryService;

        $service->generateForCards([$this->card()]);
        $result = $service->generateForCards([$this->card(['revenue_30d' => 999.0])]);

        $this->assertSame(['generated' => 0, 'skipped' => 0, 'failed' => ['B1TEST'], 'failure_reasons' => ['B1TEST' => 'HTTP 500 api_error: boom']], $result);
        $this->assertDatabaseHas('control_centre_ai_summaries', ['asin' => 'B1TEST', 'summary' => 'Good summary.']);
    }

    public function test_missing_api_key_reports_failed_and_writes_nothing(): void
    {
        config(['services.anthropic.api_key' => null]);
        Http::fake();

        $result = (new AiSummaryService)->generateForCards([$this->card()]);

        $this->assertSame(['generated' => 0, 'skipped' => 0, 'failed' => ['B1TEST'], 'failure_reasons' => ['B1TEST' => 'ANTHROPIC_API_KEY not configured']], $result);
        $this->assertSame(0, ControlCentreAiSummary::count());
    }

    public function test_an_overloaded_api_reports_the_real_reason(): void
    {
        Http::fake(['api.anthropic.test/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)]);

        $result = (new AiSummaryService)->generateForCards([$this->card()]);

        $this->assertSame(['B1TEST' => 'HTTP 529 overloaded_error: Overloaded'], $result['failure_reasons']);
    }

    public function test_unencodable_card_data_fails_with_a_reason_and_never_calls_the_api(): void
    {
        Http::fake();

        $result = (new AiSummaryService)->generateForCards([$this->card(['revenue_30d' => INF])]);

        $this->assertSame(['B1TEST'], $result['failed']);
        $this->assertStringContainsString('not JSON-encodable', $result['failure_reasons']['B1TEST']);
        Http::assertNothingSent();
    }

    public function test_a_connection_failure_on_one_card_does_not_abort_the_rest(): void
    {
        Http::fake(['api.anthropic.test/*' => Http::sequence()
            ->pushFailedConnection()
            ->push($this->textResponse('Second card is fine.'))]);

        $second = $this->card(['product' => Product::make(['asin' => 'B2TEST', 'sku' => 'SKU2', 'title' => 'Second', 'cogs' => 5.0])]);
        $result = (new AiSummaryService)->generateForCards([$this->card(), $second]);

        $this->assertSame(1, $result['generated']);
        $this->assertSame(['B1TEST'], $result['failed']);
        $this->assertStringStartsWith('connection failed', $result['failure_reasons']['B1TEST']);
    }
}
