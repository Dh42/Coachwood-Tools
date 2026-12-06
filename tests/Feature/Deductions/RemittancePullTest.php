<?php

namespace Tests\Feature\Deductions;

use App\Deductions\RemittanceStore;
use App\Models\Remittance;
use App\Models\RemittanceLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * deductions:pull against a faked Finance Remittance API (2026-03-17): paging,
 * categories, what's fetched again, what people set surviving a re-read, and
 * that it only reads. Every value is made up.
 */
class RemittancePullTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0: string, 1: string, 2: array}> */
    private array $sent = [];

    private string $status = 'SUCCESSFUL';

    private int $headerStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-02 12:00:00');
        Sleep::fake();
        config([
            'services.sp_api.base_url' => 'https://sp-api.test', 'services.sp_api.client_id' => 'test-client-id',
            'services.sp_api.client_secret' => 'test-client-secret', 'services.sp_api.vendor_refresh_token' => 'vendor-refresh-token',
        ]);
        Http::fake(fn (Request $request) => $this->amazon($request));
    }

    private function money(float $amount): array
    {
        return ['currencyCode' => 'CAD', 'currencyAmount' => $amount];
    }

    private function amazon(Request $request)
    {
        if (str_contains($request->url(), 'api.amazon.com/auth/o2/token')) {
            return Http::response(['access_token' => 'fake-token']);
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $this->sent[] = [$request->method(), $path, $query];

        if ($path === '/finances/remittances/2026-03-17/remittances') {
            if ($this->headerStatus !== 200) {
                return Http::response(['errors' => [['code' => 'Unauthorized', 'message' => 'Access to requested resource is denied.']]], $this->headerStatus);
            }

            return isset($query['nextToken'])
                ? Http::response(['remittances' => [$this->header('900002', '2026-11-20T00:00:00Z', 2)]])
                : Http::response(['remittances' => [$this->header('900001', '2026-11-05T00:00:00Z', 3)], 'nextToken' => 'page-2', 'numOfRecords' => 2]);
        }
        if ($path === '/finances/remittances/2026-03-17/remittances/900001') {
            return isset($query['nextTokenForLineItems'])
                ? Http::response(['remittanceItems' => [$this->item('SHORT-77SCR', -120.00, 'Shortage claim')]])
                : Http::response(['remittanceItems' => [
                    $this->item('INV-1001', 1000.00, 'Invoice', terms: -20.00),
                    $this->item('COOP-55', -50.00, 'Freight Allowance accrual'),
                ], 'nextTokenForLineItems' => 'lines-2']);
        }
        if ($path === '/finances/remittances/2026-03-17/remittances/900002') {
            return Http::response(['remittanceItems' => [
                $this->item('INV-1002', 500.00, 'Invoice'),
                $this->item('MYSTERY-1', -30.00, 'Something new'),
            ]]);
        }

        return Http::response(['errors' => [['code' => 'NotFound', 'message' => 'no']]], 404);
    }

    private function header(string $id, string $date, int $lines): array
    {
        return ['uniquePaymentId' => $id, 'paymentNumber' => 'P'.$id, 'paymentDate' => $date, 'paymentAmount' => $this->money(0),
            'remittanceStatus' => $this->status, 'paymentMethod' => 'EFT', 'lineItemCount' => $lines,
            'relatedIdentifiers' => [['relatedIdentifierName' => 'VENDOR_CODE', 'relatedIdentifierValue' => ['MADE1']]]];
    }

    private function item(string $invoice, float $amount, string $description, ?float $terms = null): array
    {
        return array_filter([
            'invoiceNumber' => $invoice, 'invoiceIssueDate' => '2026-10-01T00:00:00Z', 'invoiceType' => 'Standard', 'description' => $description,
            'totalAmount' => $this->money($amount), 'netAmountPaid' => $this->money($amount + ($terms ?? 0)),
            'netAmountPaidBreakdown' => $terms !== null ? [['breakdownType' => 'AmountPaid', 'breakdownAmount' => $this->money($amount + $terms)], ['breakdownType' => 'TermsDiscountTaken', 'breakdownAmount' => $this->money($terms)]] : null,
        ], fn ($v) => $v !== null);
    }

    public function test_it_pages_through_payments_and_lines_and_categorises_each_line(): void
    {
        $this->artisan('deductions:pull')->expectsOutputToContain('2 payment(s) read, 2 fetched with 5 line(s), 0 not saved. Status ok.')->assertSuccessful();

        $this->assertSame(['GET'], collect($this->sent)->pluck(0)->unique()->values()->all(), 'it only reads');
        $this->assertSame(2, Remittance::count());
        $lines = RemittanceLine::orderBy('invoice_number')->get()->keyBy('invoice_number');
        $this->assertSame(['COOP-55', 'INV-1001', 'INV-1002', 'MYSTERY-1', 'SHORT-77SCR'], $lines->keys()->all());
        $this->assertSame(['co-op', 'freight', 'accepted'], [$lines['COOP-55']->category, $lines['COOP-55']->nrp_rate_key, $lines['COOP-55']->dispute_status]);
        $this->assertSame(['payment', null], [$lines['INV-1001']->category, $lines['INV-1001']->dispute_status]);
        $this->assertEquals(20.0, $lines['INV-1001']->terms_discount);
        $this->assertSame(['shortage', 'undisputed'], [$lines['SHORT-77SCR']->category, $lines['SHORT-77SCR']->dispute_status]);
        $this->assertSame('other', $lines['MYSTERY-1']->category);
        $this->assertSame('MADE1', Remittance::where('unique_payment_id', '900001')->value('vendor_codes'));

        $pull = DB::table('finance_pulls')->first();
        $this->assertSame(['remittances', 'ok', '2026-10-03'], [$pull->kind, $pull->status, substr((string) $pull->window_from, 0, 10)]);
    }

    public function test_a_finished_payment_isnt_fetched_again_and_a_dispute_survives_a_re_read(): void
    {
        $this->status = 'IN_PROGRESS';
        $this->artisan('deductions:pull')->assertSuccessful();
        $shortage = RemittanceLine::where('invoice_number', 'SHORT-77SCR')->first();
        $shortage->update(['dispute_status' => 'disputed', 'dispute_note' => 'Case made-up-1', 'dispute_updated_by' => null, 'dispute_updated_at' => now()]);

        // In progress: read again, the note kept.
        $this->status = 'SUCCESSFUL';
        $this->sent = [];
        $this->artisan('deductions:pull')->expectsOutputToContain('2 fetched')->assertSuccessful();
        $again = RemittanceLine::where('invoice_number', 'SHORT-77SCR')->first();
        $this->assertSame(['disputed', 'Case made-up-1'], [$again->dispute_status, $again->dispute_note]);

        // Finished and unchanged: only the headers are read.
        $this->sent = [];
        $this->artisan('deductions:pull')->expectsOutputToContain('2 payment(s) read, 0 fetched')->assertSuccessful();
        $this->assertSame(['/finances/remittances/2026-03-17/remittances'], collect($this->sent)->pluck(1)->unique()->values()->all());
        $this->assertSame(5, RemittanceLine::count());
    }

    public function test_the_apis_copy_replaces_an_uploaded_payment_keeping_its_dispute(): void
    {
        app(RemittanceStore::class)->save(
            ['source_key' => 'upload:P900001', 'source' => 'upload', 'payment_number' => 'P900001', 'payment_date' => '2026-11-05', 'payment_amount' => 0],
            [['invoice_number' => 'SHORT-77SCR', 'amount' => -120.0, 'description' => 'Shortage claim']],
        );
        RemittanceLine::first()->update(['dispute_status' => 'won', 'dispute_note' => 'Made-up case won', 'dispute_updated_at' => now()]);

        $this->artisan('deductions:pull')->assertSuccessful();

        $this->assertFalse(Remittance::where('source', 'upload')->exists());
        $line = RemittanceLine::where('invoice_number', 'SHORT-77SCR')->first();
        $this->assertSame(['won', 'Made-up case won', 'api'], [$line->dispute_status, $line->dispute_note, $line->remittance->source]);
    }

    public function test_a_refused_call_fails_the_pull_without_saving_anything(): void
    {
        $this->headerStatus = 403;

        $this->artisan('deductions:pull')->expectsOutputToContain('Status failed')->assertFailed();

        $this->assertSame(0, Remittance::count());
        $pull = DB::table('finance_pulls')->first();
        $this->assertSame('failed', $pull->status);
        $this->assertStringContainsString('HTTP 403', $pull->error);
    }
}
