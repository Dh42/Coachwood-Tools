<?php

namespace Tests\Feature\Amazon;

use App\Amazon\Ingestion\Fetcher;
use App\Amazon\Ingestion\FetchResult;
use App\Amazon\Ingestion\IngestionPipeline;
use App\Forecast\ForecastInputs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeFetcher;
use Tests\TestCase;

/**
 * `amazon:ingest open-purchase-orders` (Phase 3, batch 4): Amazon's open POs
 * (New and Acknowledged) created in the last 180 days, as the old Stock
 * Forecast read them live. The table holds only the latest pull, so a PO
 * Amazon has closed drops out; the daily PO snapshot only re-reads 14 days.
 * Every value is invented.
 */
class OpenPurchaseOrdersTest extends TestCase
{
    use RefreshDatabase;

    private FakeFetcher $amazon;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 12:00:00');
        Storage::fake('local');
        $this->amazon = new FakeFetcher;
        $this->app->instance(Fetcher::class, $this->amazon);
    }

    private function order(string $po, string $state, int $cases): array
    {
        return ['purchaseOrderNumber' => $po, '_state' => $state, 'orderDetails' => [
            'purchaseOrderDate' => '2026-09-01T10:00:00Z', 'shipWindow' => '2026-09-08T07:00:00Z--2026-09-15T07:00:00Z', 'shipToParty' => ['partyId' => 'YYZ9'],
            'items' => [['amazonProductIdentifier' => 'B0MADEUP01', 'vendorProductIdentifier' => 'SKU-1', 'orderedQuantity' => ['amount' => $cases, 'unitOfMeasure' => 'Cases', 'unitSize' => 12], 'netCost' => ['amount' => 15.5, 'currencyCode' => 'CAD']]],
        ]];
    }

    public function test_it_keeps_only_the_latest_pull_of_open_orders_over_180_days(): void
    {
        $this->amazon->push(FetchResult::ok(json_encode(['orders' => [$this->order('PO-MADEUP-1', 'New', 2), $this->order('PO-MADEUP-2', 'Acknowledged', 3)]])));
        $this->artisan('amazon:ingest', ['source' => 'open-purchase-orders'])->assertSuccessful();

        $this->assertSame(['2026-05-24T00:00:00Z', ['New', 'Acknowledged']], [
            $this->amazon->requests[0]->payload['createdAfter'], $this->amazon->requests[0]->payload['states'],
        ]);
        $this->assertSame([24, 36], DB::table('amazon_open_po_lines')->orderBy('po_number')->pluck('requested_quantity')->map(fn ($q) => (int) $q)->all());

        // The next day Amazon has closed PO 2: it is no longer open.
        Carbon::setTestNow('2026-11-21 12:00:00');
        $this->amazon->push(FetchResult::ok(json_encode(['orders' => [$this->order('PO-MADEUP-1', 'Acknowledged', 2)]])));
        $this->artisan('amazon:ingest', ['source' => 'open-purchase-orders'])->assertSuccessful();

        $this->assertSame(['PO-MADEUP-1'], DB::table('amazon_open_po_lines')->pluck('po_number')->all());
        $this->assertSame('Acknowledged', DB::table('amazon_open_po_lines')->value('status'));
        $this->assertSame(0, DB::table('amazon_po_lines')->count(), 'the PO snapshot history is not touched');
    }

    public function test_a_failed_pull_leaves_the_last_open_orders_in_place(): void
    {
        $this->amazon->push(FetchResult::ok(json_encode(['orders' => [$this->order('PO-MADEUP-1', 'New', 2)]])));
        $this->artisan('amazon:ingest', ['source' => 'open-purchase-orders'])->assertSuccessful();

        Carbon::setTestNow('2026-11-21 12:00:00');
        $this->amazon->push(FetchResult::failed('http_500', 'Made-up failure.'));
        $this->artisan('amazon:ingest', ['source' => 'open-purchase-orders']);

        $this->assertSame(1, DB::table('amazon_open_po_lines')->count());
    }

    public function test_a_pull_with_no_open_orders_waits_for_a_person_then_empties_the_table(): void
    {
        $this->amazon->push(FetchResult::ok(json_encode(['orders' => [$this->order('PO-MADEUP-1', 'New', 2)]])));
        $this->artisan('amazon:ingest', ['source' => 'open-purchase-orders'])->assertSuccessful();

        // Phase 1's rule: no rows where there were rows is quarantined, not published.
        Carbon::setTestNow('2026-11-21 12:00:00');
        $this->amazon->push(FetchResult::ok(json_encode(['orders' => []])));
        $this->artisan('amazon:ingest', ['source' => 'open-purchase-orders']);
        $this->assertSame(1, DB::table('amazon_open_po_lines')->count());
        $this->assertSame('2026-11-20 12:00:00', (new ForecastInputs)->openOrdersPulledAt());

        // Released on Data Reliability: every PO has closed, and the pull counts as fresh.
        Carbon::setTestNow('2026-11-21 12:30:00');
        $coverage = DB::table('amazon_ingestion_coverage')->where('metric_family', 'open_purchase_orders')->where('status', 'quarantined')->sole();
        app(IngestionPipeline::class)->release((int) $coverage->id);

        $this->assertSame(0, DB::table('amazon_open_po_lines')->count());
        $this->assertSame('2026-11-21 12:30:00', (new ForecastInputs)->openOrdersPulledAt());
    }
}
