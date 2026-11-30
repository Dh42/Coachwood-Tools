<?php

namespace Tests\Feature\Console;

use App\Models\GeoSalesCurrent;
use App\Models\GeoSalesSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeoSnapshotCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sp_api.base_url' => 'https://sp-api.test',
            'services.sp_api.client_id' => 'id',
            'services.sp_api.client_secret' => 'secret',
            'services.sp_api.vendor_refresh_token' => 'vendor-token',
            'services.sp_api.vendor_marketplace_id' => 'A2EUQ1WTGCTBG2',
        ]);

        $jsonl = json_encode([
            'startDate' => '2026-08-16', 'endDate' => '2026-08-22',
            'metrics' => [[
                'groupByKey' => ['asin' => 'B1TEST', 'shipToCountryCode' => 'CA', 'shipToStateOrProvince' => 'ONTARIO'],
                'metrics' => ['shippedOrders' => ['shippedUnitsWithRevenue' => ['units' => 12, 'value' => ['amount' => 199.99, 'currencyCode' => 'CAD']]]],
            ]],
        ]);

        Http::fake([
            'api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'fake']),
            'sp-api.test/dataKiosk/2023-11-15/queries' => Http::response(['queryId' => 'q-1'], 202),
            'sp-api.test/dataKiosk/2023-11-15/queries/q-1' => Http::response(['processingStatus' => 'DONE', 'dataDocumentId' => 'doc-1']),
            'sp-api.test/dataKiosk/2023-11-15/documents/doc-1' => Http::response(['documentUrl' => 'https://doc.test/geo.jsonl']),
            'doc.test/geo.jsonl' => Http::response(gzencode($jsonl)),
        ]);
    }

    public function test_snapshot_pulls_both_grains_and_refreshes_current(): void
    {
        $this->artisan('geo:snapshot')->assertSuccessful();

        $this->assertSame(2, GeoSalesSnapshot::where('asin', 'B1TEST')->count()); // one per grain
        $current = GeoSalesCurrent::where('asin', 'B1TEST')->get();
        $this->assertSame(2, $current->count());
        $this->assertSame(12, $current->first()->units);
    }

    public function test_the_pull_asks_amazon_for_canadian_dollars(): void
    {
        // Found issue 45: without currencyCode Data Kiosk answers in USD.
        $this->artisan('geo:snapshot')->assertSuccessful();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/dataKiosk/2023-11-15/queries')
            && str_contains((string) json_decode($request->body(), true)['query'], 'currencyCode: "CAD"'));
        $this->assertSame(['CAD'], GeoSalesCurrent::distinct()->pluck('revenue_currency')->all());
    }
}
