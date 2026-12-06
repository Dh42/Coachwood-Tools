<?php

namespace Tests\Feature\Deductions;

use App\Console\Commands\DeductionsPullCommand;
use App\Models\Remittance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * deductions:pull when Amazon's paging misbehaves. The first server run
 * (2026-12-06) asked for one payment's lines for 7½ hours because a
 * next-page token kept coming back. Every value is made up.
 */
class RemittancePagingTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> path => calls */
    private array $calls = [];

    /** @var array<string, callable(array): mixed> payment id => line response for a query */
    private array $lines = [];

    /** @var array<string, ?int> payment id => lineItemCount */
    private array $payments = [];

    /** @var list<int> statuses to answer before the first header page succeeds */
    private array $headerFailures = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-02 12:00:00');
        Sleep::fake();
        config([
            'services.sp_api.base_url' => 'https://sp-api.test', 'services.sp_api.client_id' => 'test-client-id',
            'services.sp_api.client_secret' => 'test-client-secret', 'services.sp_api.vendor_refresh_token' => 'vendor-refresh-token',
        ]);
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.amazon.com/auth/o2/token')) {
                return Http::response(['access_token' => 'fake-token']);
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->calls[$path] = ($this->calls[$path] ?? 0) + 1;

            if ($path === '/finances/remittances/2026-03-17/remittances') {
                if ($this->headerFailures !== []) {
                    return Http::response(['errors' => [['code' => 'QuotaExceeded', 'message' => 'You exceeded your quota for the requested resource.']]], array_shift($this->headerFailures));
                }

                return Http::response(['remittances' => collect($this->payments)->map(fn ($count, $id) => array_filter([
                    'uniquePaymentId' => (string) $id, 'paymentNumber' => 'P'.$id, 'paymentDate' => '2026-11-05T00:00:00Z',
                    'paymentAmount' => ['currencyCode' => 'CAD', 'currencyAmount' => 0], 'remittanceStatus' => 'SUCCESSFUL', 'lineItemCount' => $count,
                ], fn ($v) => $v !== null))->values()->all(), 'nextToken' => '']);
            }
            $id = basename($path);

            return Http::response(($this->lines[$id])($query));
        });
    }

    private static function items(string $prefix, int $n): array
    {
        return array_map(fn ($i) => ['invoiceNumber' => "{$prefix}-{$i}", 'invoiceType' => 'Standard', 'description' => 'Invoice',
            'totalAmount' => ['currencyCode' => 'CAD', 'currencyAmount' => 10.0]], range(1, $n));
    }

    private function linesCalls(string $id): int
    {
        return $this->calls['/finances/remittances/2026-03-17/remittances/'.$id] ?? 0;
    }

    public function test_a_token_on_the_last_page_or_an_empty_token_ends_the_paging(): void
    {
        // All 3 lines counted by the header are in, and Amazon still sends a token.
        $this->payments = ['700001' => 3, '700002' => null];
        $this->lines['700001'] = fn () => ['remittanceItems' => self::items('A', 3), 'nextTokenForLineItems' => 'more'];
        // No line count, and an empty token.
        $this->lines['700002'] = fn () => ['remittanceItems' => self::items('B', 2), 'nextTokenForLineItems' => ''];

        $this->artisan('deductions:pull')
            ->expectsOutputToContain('#1, dated 2026-11-05: 3 of 3 line(s) in 1 page(s)')
            ->expectsOutputToContain('2 payment(s) read, 2 fetched with 5 line(s), 0 not saved. Status ok.')
            ->assertSuccessful();

        $this->assertSame([1, 1, 1], [$this->linesCalls('700001'), $this->linesCalls('700002'), $this->calls['/finances/remittances/2026-03-17/remittances']]);
    }

    public function test_a_repeated_token_leaves_that_payment_unsaved_and_the_others_are_still_read(): void
    {
        $this->payments = ['700001' => null, '700002' => 4];
        // Amazon ignores the token and sends the first page again, forever.
        $this->lines['700001'] = fn () => ['remittanceItems' => self::items('A', 2), 'nextTokenForLineItems' => 'same'];
        $this->lines['700002'] = fn (array $q) => isset($q['nextTokenForLineItems'])
            ? ['remittanceItems' => self::items('C', 2)]
            : ['remittanceItems' => self::items('B', 2), 'nextTokenForLineItems' => 'p2'];

        $this->artisan('deductions:pull')
            ->expectsOutputToContain('not saved. Amazon sent the same next-page token twice, after 2 page(s).')
            ->expectsOutputToContain('2 payment(s) read, 1 fetched with 4 line(s), 1 not saved. Status failed.')
            ->expectsOutputToContain('1 payment(s) not saved: Payment #1, dated 2026-11-05: Amazon repeated a next-page token.')
            ->assertFailed();

        $this->assertSame(2, $this->linesCalls('700001'), 'it stops at the second page, not after hours');
        $this->assertSame(['700002'], Remittance::pluck('unique_payment_id')->all());
        $this->assertSame(['failed', 1], [DB::table('finance_pulls')->value('status'), json_decode(DB::table('finance_pulls')->value('counts'), true)['skipped']]);
    }

    public function test_a_payment_that_never_stops_paging_is_capped(): void
    {
        $this->payments = ['700001' => null];
        $this->lines['700001'] = fn (array $q) => ['remittanceItems' => self::items('A', 1), 'nextTokenForLineItems' => 't'.(((int) substr($q['nextTokenForLineItems'] ?? 't0', 1)) + 1)];

        $this->artisan('deductions:pull')->expectsOutputToContain('still reading, 25 page(s), 25 line(s) so far.')
            ->expectsOutputToContain('Still more pages after 500.')->assertFailed();

        $this->assertSame(500, $this->linesCalls('700001'));
        $this->assertSame(0, Remittance::count());
    }

    public function test_calls_are_paced_and_a_429_backs_off_longer_each_time(): void
    {
        $this->payments = ['700001' => 1];
        $this->lines['700001'] = fn () => ['remittanceItems' => self::items('A', 1)];
        $this->headerFailures = [429, 429];

        $this->artisan('deductions:pull')->expectsOutputToContain('Amazon answered HTTP 429; waiting 5 s.')
            ->expectsOutputToContain('Amazon answered HTTP 429; waiting 10 s.')->assertSuccessful();

        Sleep::assertSlept(fn ($d) => (int) $d->totalSeconds === 5, 1);
        Sleep::assertSlept(fn ($d) => (int) $d->totalSeconds === 10, 1);
        // Calls 2 to 4 each wait out the 2-second pace first; the waits come to just under 2 s each.
        Sleep::assertSlept(fn ($d) => $d->totalMilliseconds > 1500 && $d->totalMilliseconds <= 2000, 3);
    }

    public function test_only_one_pull_runs_at_a_time_and_a_dead_ones_row_is_closed(): void
    {
        $this->payments = [];
        DB::table('finance_pulls')->insert(['kind' => 'remittances', 'status' => 'running', 'started_at' => now()->subHours(3)]);

        $lock = Cache::lock(DeductionsPullCommand::LOCK, 60);
        $lock->get();
        $this->artisan('deductions:pull')->expectsOutputToContain('Another deductions:pull is running, so this one stops.')->assertSuccessful();
        $this->assertSame([], $this->calls);
        $this->assertSame('running', DB::table('finance_pulls')->value('status'));
        $lock->release();

        $this->artisan('deductions:pull')->expectsOutputToContain('1 earlier pull(s) that never finished marked stopped.')->assertSuccessful();
        $this->assertSame(['stopped', 'empty'], DB::table('finance_pulls')->orderBy('id')->pluck('status')->all());
    }
}
