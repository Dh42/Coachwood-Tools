<?php

namespace Tests\Feature\Console;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Ported from the old app's VcBirdseyeSummarizeCommandTest. */
class ControlCentreSummarizeCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.api_key' => 'test-key', 'services.anthropic.base_url' => 'https://api.anthropic.test', 'services.anthropic.model' => 'test-model']);
        Http::fake(['api.anthropic.test/*' => Http::response(['content' => [['type' => 'text', 'text' => 'A short summary.']]])]);
    }

    public function test_summarizes_every_active_product_by_default(): void
    {
        Product::create(['asin' => 'B1A', 'sku' => 'SKU-A', 'title' => 'Product A', 'type' => 't', 'active' => true]);
        Product::create(['asin' => 'B1B', 'sku' => 'SKU-B', 'title' => 'Product B', 'type' => 't', 'active' => true]);

        $this->artisan('control-centre:summarize')->assertSuccessful();

        $this->assertDatabaseHas('control_centre_ai_summaries', ['asin' => 'B1A']);
        $this->assertDatabaseHas('control_centre_ai_summaries', ['asin' => 'B1B']);
    }

    public function test_asin_option_scopes_to_one_product(): void
    {
        Product::create(['asin' => 'B1A', 'sku' => 'SKU-A', 'title' => 'Product A', 'type' => 't', 'active' => true]);
        Product::create(['asin' => 'B1B', 'sku' => 'SKU-B', 'title' => 'Product B', 'type' => 't', 'active' => true]);

        $this->artisan('control-centre:summarize', ['--asin' => 'B1A'])->assertSuccessful();

        $this->assertDatabaseHas('control_centre_ai_summaries', ['asin' => 'B1A']);
        $this->assertDatabaseMissing('control_centre_ai_summaries', ['asin' => 'B1B']);
        Http::assertSentCount(1);
    }

    public function test_fails_cleanly_with_no_active_products(): void
    {
        $this->artisan('control-centre:summarize')->assertFailed();
        Http::assertNothingSent();
    }
}
