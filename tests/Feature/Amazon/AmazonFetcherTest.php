<?php

namespace Tests\Feature\Amazon;

use App\Amazon\Ingestion\AmazonFetcher;
use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\Sources\DataKioskDaily;
use App\Amazon\Ingestion\Sources\VendorSalesDaily;
use App\Amazon\Ingestion\Sources\WeeklySubscriptions;
use App\Amazon\Ingestion\Window;
use App\Amazon\Probe\ProbeClient;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * AmazonFetcher against a faked SP-API: the report, Data Kiosk and
 * Replenishment flows, and that it only ever reads. Every value is made up.
 */
class AmazonFetcherTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0: string, 1: string}> method, path */
    private array $sent = [];

    private string $reportEnd = 'DONE';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 12:00:00');
        Sleep::fake();
        config([
            'services.sp_api.base_url' => 'https://sp-api.test',
            'services.sp_api.client_id' => 'test-client-id',
            'services.sp_api.client_secret' => 'test-client-secret',
            'services.sp_api.vendor_refresh_token' => 'vendor-refresh-token',
        ]);
        Http::fake(fn (Request $request) => $this->amazon($request));
    }

    private function amazon(Request $request)
    {
        $url = $request->url();
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (str_contains($url, 'api.amazon.com/auth/o2/token')) {
            return Http::response(['access_token' => 'fake-token']);
        }
        if (str_starts_with($url, 'https://docs.test/')) {
            return str_contains($url, 'report')
                ? Http::response(gzencode(json_encode(['salesByAsin' => [['asin' => 'B0MADEUP01', 'startDate' => '2026-11-10', 'endDate' => '2026-11-10', 'orderedUnits' => 3]]])))
                : Http::response(gzencode('{"startDate":"2026-11-10","endDate":"2026-11-10","metrics":[]}'."\n"));
        }
        $this->sent[] = [$request->method(), $path];

        return match (true) {
            $path === '/reports/2021-06-30/reports' => Http::response(['reportId' => 'r-1'], 202),
            $path === '/reports/2021-06-30/reports/r-1' => Http::response(['processingStatus' => $this->reportEnd, 'reportDocumentId' => $this->reportEnd === 'CANCELLED' ? null : 'd-1']),
            $path === '/reports/2021-06-30/documents/d-1' => Http::response(['url' => 'https://docs.test/report', 'compressionAlgorithm' => 'GZIP']),
            $path === '/dataKiosk/2023-11-15/queries' => str_contains($request->data()['query'], 'customerReturns')
                ? Http::response(['errors' => [['code' => 'InvalidInput', 'message' => "Validation error of type FieldUndefined: Field 'customerReturns' in type 'CustomerSatisfaction' is undefined"]]], 400)
                : Http::response(['queryId' => 'q-1'], 202),
            $path === '/dataKiosk/2023-11-15/queries/q-1' => Http::response(['processingStatus' => 'DONE', 'dataDocumentId' => 'k-1']),
            $path === '/dataKiosk/2023-11-15/documents/k-1' => Http::response(['documentUrl' => 'https://docs.test/kiosk']),
            $path === '/replenishment/2022-11-07/offers/metrics/search' => Http::response(['offers' => [['asin' => 'B0MADEUP01', 'timeInterval' => ['startDate' => '2026-11-08T00:00:00Z', 'endDate' => '2026-11-14T23:59:59Z'], 'activeSubscriptions' => 4]]]),
            default => Http::response(['errors' => [['message' => 'unexpected']]], 404),
        };
    }

    public function test_a_report_is_created_polled_and_its_gzipped_document_read(): void
    {
        $result = app(AmazonFetcher::class)->fetch(app(VendorSalesDaily::class)->request(Window::of('2026-11-05', '2026-11-17')));

        $this->assertSame(['ok', 'r-1', 'd-1'], [$result->status, $result->amazonRequestId, $result->documentId]);
        $this->assertStringContainsString('"orderedUnits":3', $result->content);
        $this->assertSame([['POST', '/reports/2021-06-30/reports'], ['GET', '/reports/2021-06-30/reports/r-1'], ['GET', '/reports/2021-06-30/documents/d-1']], $this->sent);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/reports/2021-06-30/reports') && $r->data()['marketplaceIds'] === ['A2EUQ1WTGCTBG2'] && $r->data()['reportType'] === 'GET_VENDOR_SALES_REPORT');
    }

    public function test_a_fatal_or_cancelled_report_is_never_an_empty_success(): void
    {
        $this->reportEnd = 'FATAL';
        $fatal = app(AmazonFetcher::class)->fetch(app(VendorSalesDaily::class)->request(Window::of('2026-11-05', '2026-11-17')));
        $this->assertSame(['failed', 'fatal'], [$fatal->status, $fatal->errorCode]);
        $this->assertNull($fatal->content);

        $this->reportEnd = 'CANCELLED';
        $this->assertSame('empty', app(AmazonFetcher::class)->fetch(app(VendorSalesDaily::class)->request(Window::of('2026-11-05', '2026-11-17')))->status);
    }

    public function test_a_data_kiosk_field_the_schema_rejects_is_dropped_and_the_query_sent_again(): void
    {
        $result = app(AmazonFetcher::class)->fetch(app(DataKioskDaily::class)->request(Window::of('2026-11-01', '2026-11-10')));

        $this->assertSame('ok', $result->status);
        $this->assertSame(['customerReturns'], $result->sent['fields_rejected']);
        $this->assertStringNotContainsString('customerReturns', $result->sent['query']);
        $this->assertStringContainsString('currencyCode: "CAD"', $result->sent['query']);
    }

    public function test_subscribe_and_save_metrics_are_read_20_asins_at_a_time(): void
    {
        foreach (range(1, 21) as $i) {
            Product::create(['asin' => sprintf('B0MADEUP%02d', $i), 'title' => "Made-up {$i}", 'type' => 'X', 'active' => true]);
        }

        $request = app(WeeklySubscriptions::class)->request(Window::of('2026-11-08', '2026-11-14'));
        $this->assertSame(['2026-11-11'], $request->payload['dates'], 'A day inside each week.');
        $result = app(AmazonFetcher::class)->fetch($request);

        $this->assertSame('ok', $result->status);
        $this->assertCount(2, array_filter($this->sent, fn ($s) => $s[1] === '/replenishment/2022-11-07/offers/metrics/search'));
        $this->assertSame([['asin' => 'B0MADEUP01', 'period_start' => '2026-11-08', 'period_end' => '2026-11-14']], array_map(
            fn ($r) => array_intersect_key($r, array_flip(['asin', 'period_start', 'period_end'])), array_slice(app(WeeklySubscriptions::class)->parse($result->content), 0, 1),
        ));
    }

    public function test_the_fetcher_only_reads(): void
    {
        app(AmazonFetcher::class)->fetch(app(VendorSalesDaily::class)->request(Window::of('2026-11-05', '2026-11-17')));
        app(AmazonFetcher::class)->fetch(app(DataKioskDaily::class)->request(Window::of('2026-11-01', '2026-11-10')));

        $writes = array_filter($this->sent, fn ($s) => $s[0] !== 'GET' && ! in_array($s[1], ['/reports/2021-06-30/reports', '/dataKiosk/2023-11-15/queries', '/replenishment/2022-11-07/offers/metrics/search'], true));
        $this->assertSame([], $writes);

        $refused = app(AmazonFetcher::class)->fetch(new FetchRequest('report', ['reportType' => 'X', 'body' => []]));
        $this->assertSame('ok', $refused->status, 'Creating a report is a read.');
        $this->expectException(\LogicException::class);
        app(ProbeClient::class)->call('PATCH', '/listings/2021-08-01/items/x/y');
    }
}
