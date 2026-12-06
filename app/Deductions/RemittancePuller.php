<?php

namespace App\Deductions;

use App\Amazon\Ingestion\AmazonFetcher;
use App\Amazon\Probe\ProbeClient;
use App\Models\Remittance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Reads Amazon's payments from the Finance Remittance API (2026-03-17),
 * through the read-only client (spec 12.1; the probe passed 2026-11-27).
 *
 * - getRemittanceHeaders: payments by payment date, at most 90 days a call
 *   and no earlier than a year ago, paged by nextToken.
 * - getRemittance: one payment's lines, paged by nextTokenForLineItems.
 *   Fetched for a payment not seen before, one whose status or line count
 *   changed, or one not yet SUCCESSFUL.
 *
 * Every pull is a finance_pulls row. A failed call fails the pull; the
 * payments already saved stay.
 *
 * Paging stops on an empty token, an empty page, once a payment has all
 * the lines its header counts (lineItemCount), or when Amazon sends a token
 * it sent before. The first run on the server (2026-12-06) asked for the
 * first payment's lines for 7½ hours, until Amazon refused with 429,
 * because Amazon kept sending a next-page token. A payment whose paging
 * goes wrong is left unsaved and named in the pull's error; the others are
 * still read. Calls are paced PACE_MS apart, and a 429 backs off for longer
 * each time.
 */
final class RemittancePuller
{
    public const BASE = '/finances/remittances/2026-03-17/remittances';

    public const MAX_DAYS_PER_CALL = 90;

    public const ATTEMPTS = 6;

    /** Seconds to wait after a 429 or 5xx, by attempt. */
    public const BACKOFF_SECONDS = [5, 10, 20, 40, 60];

    /** At least this long between calls. */
    public const PACE_MS = 2000;

    /** A payment needing more pages than this is left unsaved. */
    public const MAX_PAGES = 500;

    /** A progress line every this many pages of one payment. */
    private const PROGRESS_PAGES = 25;

    private ?float $lastCallAt = null;

    /** @var callable(string): void */
    private $say;

    public function __construct(private readonly ProbeClient $client, private readonly RemittanceStore $store) {}

    /**
     * Marks remittance pulls left 'running' as stopped. Call it only while
     * holding the deductions:pull lock, when no other pull can be running.
     */
    public function closeAbandoned(): int
    {
        return DB::table('finance_pulls')->where('kind', 'remittances')->where('status', 'running')
            ->update(['status' => 'stopped', 'error' => 'Stopped before it finished: the process ended.', 'finished_at' => now()]);
    }

    /**
     * @param  (callable(string): void)|null  $progress  told about each payment (dates and counts only)
     * @return array{pull_id: int, status: string, headers: int, fetched: int, lines: int, skipped: int, error: ?string}
     */
    public function pull(CarbonImmutable $from, CarbonImmutable $to, ?callable $progress = null): array
    {
        $this->say = $progress ?? fn (string $line) => null;
        $earliest = CarbonImmutable::now()->subYear()->addDay()->startOfDay();
        $from = $from->max($earliest)->startOfDay();
        $to = $to->min(CarbonImmutable::now());
        $pullId = DB::table('finance_pulls')->insertGetId(['kind' => 'remittances', 'window_from' => $from->toDateString(), 'window_to' => $to->toDateString(), 'started_at' => now()]);
        $counts = ['headers' => 0, 'fetched' => 0, 'lines' => 0, 'skipped' => 0];
        $error = null;
        $skipped = [];

        try {
            for ($start = $from; $start->lt($to); $start = $start->addDays(self::MAX_DAYS_PER_CALL)) {
                $end = $start->addDays(self::MAX_DAYS_PER_CALL)->subSecond()->min($to);
                ($this->say)(sprintf('Payments dated %s to %s:', $start->toDateString(), $end->toDateString()));
                foreach ($this->headers($start, $end) as $header) {
                    $counts['headers']++;
                    $result = $this->maybeFetch($header, $counts['headers']);
                    if (is_string($result)) {
                        $counts['skipped']++;
                        $skipped[] = $result;
                    } elseif ($result !== null) {
                        $counts['fetched']++;
                        $counts['lines'] += $result;
                    }
                }
            }
        } catch (Throwable $e) {
            $error = AmazonFetcher::clip(class_basename($e).': '.$e->getMessage());
        }
        if ($error === null && $skipped !== []) {
            $error = AmazonFetcher::clip(sprintf('%d payment(s) not saved: %s', count($skipped), implode(' ', array_slice($skipped, 0, 3))));
        }

        $status = $error !== null ? 'failed' : ($counts['headers'] === 0 ? 'empty' : 'ok');
        DB::table('finance_pulls')->where('id', $pullId)->update(['status' => $status, 'counts' => json_encode($counts), 'error' => $error, 'finished_at' => now()]);

        return ['pull_id' => $pullId, 'status' => $status, 'error' => $error] + $counts;
    }

    /** @return iterable<array<string, mixed>> */
    private function headers(CarbonImmutable $start, CarbonImmutable $end): iterable
    {
        $nextToken = null;
        $seen = [];
        do {
            $body = $this->get(self::BASE, array_filter([
                'marketplaceId' => self::marketplace(), 'startDate' => $start->utc()->format('Y-m-d\TH:i:s\Z'),
                'endDate' => $end->utc()->format('Y-m-d\TH:i:s\Z'), 'nextToken' => $nextToken,
            ]));
            $page = $body['remittances'] ?? [];
            yield from $page;
            $nextToken = self::token($body['nextToken'] ?? null);
            if ($nextToken !== null && isset($seen[$nextToken])) {
                throw new RuntimeException('Amazon sent the same next-page token twice while listing payments.');
            }
            $seen[(string) $nextToken] = true;
        } while ($nextToken !== null && $page !== []);
    }

    /** @return int|string|null lines saved; null when the stored copy is current; a reason when the payment was left unsaved */
    private function maybeFetch(array $header, int $n): int|string|null
    {
        $id = (string) $header['uniquePaymentId'];
        $values = self::headerValues($header);
        $stored = Remittance::where('source_key', 'api:'.$id)->first();
        $current = $stored !== null && $stored->lines_fetched_at !== null && $stored->remittance_status === 'SUCCESSFUL'
            && $stored->remittance_status === $values['remittance_status'] && $stored->line_count === $values['line_count'];
        $label = sprintf('#%d, dated %s', $n, $values['payment_date']);
        if ($current) {
            $stored->fill($values)->save();
            ($this->say)("  {$label}: already saved.");

            return null;
        }

        $expected = $values['line_count'];
        $lines = [];
        $pages = 0;
        $nextToken = null;
        $seen = [];
        $started = microtime(true);
        while (true) {
            $body = $this->get(self::BASE.'/'.rawurlencode($id), array_filter(['marketplaceId' => self::marketplace(), 'nextTokenForLineItems' => $nextToken]));
            $pages++;
            $page = $body['remittanceItems'] ?? [];
            foreach ($page as $item) {
                $lines[] = self::lineValues($item);
            }
            $nextToken = self::token($body['nextTokenForLineItems'] ?? null);

            if ($nextToken === null || $page === [] || ($expected !== null && count($lines) >= $expected)) {
                break;
            }
            if (isset($seen[$nextToken])) {
                ($this->say)("  {$label}: not saved. Amazon sent the same next-page token twice, after {$pages} page(s).");

                return "Payment {$label}: Amazon repeated a next-page token.";
            }
            if ($pages >= self::MAX_PAGES) {
                ($this->say)("  {$label}: not saved. Still more pages after ".self::MAX_PAGES.'.');

                return "Payment {$label}: more than ".self::MAX_PAGES.' pages of lines.';
            }
            $seen[$nextToken] = true;
            if ($pages % self::PROGRESS_PAGES === 0) {
                ($this->say)(sprintf('  %s: still reading, %d page(s), %d line(s) so far.', $label, $pages, count($lines)));
            }
        }

        $this->store->save($values, $lines);
        ($this->say)(sprintf('  %s: %d%s line(s) in %d page(s), %.0f s.', $label, count($lines), $expected !== null ? ' of '.$expected : '', $pages, microtime(true) - $started));

        return count($lines);
    }

    /** A next-page token, or null for a missing or empty one. */
    private static function token(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** @return array<string, mixed> */
    public static function headerValues(array $h): array
    {
        $vendorCodes = [];
        foreach ($h['relatedIdentifiers'] ?? [] as $r) {
            if (($r['relatedIdentifierName'] ?? null) === 'VENDOR_CODE') {
                array_push($vendorCodes, ...(array) ($r['relatedIdentifierValue'] ?? []));
            }
        }

        return [
            'source_key' => 'api:'.$h['uniquePaymentId'], 'source' => 'api', 'unique_payment_id' => (string) $h['uniquePaymentId'],
            'payment_number' => isset($h['paymentNumber']) ? (string) $h['paymentNumber'] : null,
            'payment_date' => CarbonImmutable::parse($h['paymentDate'])->toDateString(),
            'payment_amount' => $h['paymentAmount']['currencyAmount'] ?? null, 'currency' => $h['paymentAmount']['currencyCode'] ?? null,
            'remittance_status' => $h['remittanceStatus'] ?? null, 'payment_method' => isset($h['paymentMethod']) ? mb_substr((string) $h['paymentMethod'], 0, 40) : null,
            'line_count' => isset($h['lineItemCount']) ? (int) $h['lineItemCount'] : null,
            'vendor_codes' => $vendorCodes === [] ? null : mb_substr(implode(',', array_unique($vendorCodes)), 0, 120),
        ];
    }

    /** @return array<string, mixed> */
    public static function lineValues(array $item): array
    {
        $breakdown = function (string $list, string $type) use ($item): ?float {
            foreach ($item[$list] ?? [] as $b) {
                if (($b['breakdownType'] ?? null) === $type) {
                    return (float) ($b['breakdownAmount']['currencyAmount'] ?? 0);
                }
            }

            return null;
        };
        $vendorCode = null;
        foreach ($item['relatedItemIdentifiers'] ?? [] as $r) {
            if (($r['relatedIdentifierName'] ?? null) === 'VENDOR_CODE') {
                $vendorCode = ((array) ($r['relatedIdentifierValue'] ?? []))[0] ?? null;
            }
        }
        $terms = $breakdown('netAmountPaidBreakdown', 'TermsDiscountTaken');

        return [
            'invoice_number' => isset($item['invoiceNumber']) ? mb_substr((string) $item['invoiceNumber'], 0, 80) : null,
            'invoice_date' => isset($item['invoiceIssueDate']) ? CarbonImmutable::parse($item['invoiceIssueDate'])->toDateString() : null,
            'invoice_type' => isset($item['invoiceType']) ? mb_substr((string) $item['invoiceType'], 0, 40) : null,
            'description' => isset($item['description']) ? mb_substr((string) $item['description'], 0, 255) : null,
            'payment_terms' => isset($item['paymentTerms']) ? mb_substr((string) $item['paymentTerms'], 0, 40) : null,
            'vendor_code' => $vendorCode,
            'amount' => (float) ($item['totalAmount']['currencyAmount'] ?? $item['netAmountPaid']['currencyAmount'] ?? 0),
            'tax_amount' => $breakdown('totalAmountBreakdown', 'TaxAmount'),
            'withholding_amount' => isset($item['withholdingAmount']) ? (float) $item['withholdingAmount']['currencyAmount'] : null,
            'terms_discount' => $terms !== null ? abs($terms) : null,
            'amount_paid' => isset($item['netAmountPaid']) ? (float) $item['netAmountPaid']['currencyAmount'] : null,
            'currency' => $item['totalAmount']['currencyCode'] ?? $item['netAmountPaid']['currencyCode'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function get(string $path, array $query): array
    {
        for ($attempt = 1; ; $attempt++) {
            if ($this->lastCallAt !== null) {
                $wait = self::PACE_MS - (int) ((microtime(true) - $this->lastCallAt) * 1000);
                if ($wait > 0) {
                    Sleep::for($wait)->milliseconds();
                }
            }
            $response = $this->client->call('GET', $path, $query);
            $this->lastCallAt = microtime(true);
            if ($response['status'] === 200) {
                return $response['body'] ?? [];
            }
            if (($response['status'] === 429 || $response['status'] >= 500) && $attempt < self::ATTEMPTS) {
                $pause = self::BACKOFF_SECONDS[$attempt - 1];
                ($this->say)("  Amazon answered HTTP {$response['status']}; waiting {$pause} s.");
                Sleep::for($pause)->seconds();

                continue;
            }
            $errors = collect($response['body']['errors'] ?? [])->map(fn ($e) => trim(($e['code'] ?? '').' '.($e['message'] ?? '')))->filter()->implode(' | ');

            throw new RuntimeException("Amazon answered HTTP {$response['status']}".($errors !== '' ? ": {$errors}" : '.'));
        }
    }

    private static function marketplace(): string
    {
        return config('services.sp_api.vendor_marketplace_id') ?: 'A2EUQ1WTGCTBG2';
    }
}
