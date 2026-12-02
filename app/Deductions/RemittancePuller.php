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
 */
final class RemittancePuller
{
    public const BASE = '/finances/remittances/2026-03-17/remittances';

    public const MAX_DAYS_PER_CALL = 90;

    public const ATTEMPTS = 6;

    public function __construct(private readonly ProbeClient $client, private readonly RemittanceStore $store) {}

    /** @return array{pull_id: int, status: string, headers: int, fetched: int, lines: int, error: ?string} */
    public function pull(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $earliest = CarbonImmutable::now()->subYear()->addDay()->startOfDay();
        $from = $from->max($earliest)->startOfDay();
        $to = $to->min(CarbonImmutable::now());
        $pullId = DB::table('finance_pulls')->insertGetId(['kind' => 'remittances', 'window_from' => $from->toDateString(), 'window_to' => $to->toDateString(), 'started_at' => now()]);
        $counts = ['headers' => 0, 'fetched' => 0, 'lines' => 0];
        $error = null;

        try {
            for ($start = $from; $start->lt($to); $start = $start->addDays(self::MAX_DAYS_PER_CALL)) {
                $end = $start->addDays(self::MAX_DAYS_PER_CALL)->subSecond()->min($to);
                foreach ($this->headers($start, $end) as $header) {
                    $counts['headers']++;
                    $lines = $this->maybeFetch($header);
                    if ($lines !== null) {
                        $counts['fetched']++;
                        $counts['lines'] += $lines;
                    }
                }
            }
        } catch (Throwable $e) {
            $error = AmazonFetcher::clip(class_basename($e).': '.$e->getMessage());
        }

        $status = $error !== null ? 'failed' : ($counts['headers'] === 0 ? 'empty' : 'ok');
        DB::table('finance_pulls')->where('id', $pullId)->update(['status' => $status, 'counts' => json_encode($counts), 'error' => $error, 'finished_at' => now()]);

        return ['pull_id' => $pullId, 'status' => $status, 'error' => $error] + $counts;
    }

    /** @return iterable<array<string, mixed>> */
    private function headers(CarbonImmutable $start, CarbonImmutable $end): iterable
    {
        $nextToken = null;
        do {
            $body = $this->get(self::BASE, array_filter([
                'marketplaceId' => self::marketplace(), 'startDate' => $start->utc()->format('Y-m-d\TH:i:s\Z'),
                'endDate' => $end->utc()->format('Y-m-d\TH:i:s\Z'), 'nextToken' => $nextToken,
            ]));
            yield from $body['remittances'] ?? [];
            $nextToken = $body['nextToken'] ?? null;
        } while ($nextToken !== null);
    }

    /** @return ?int lines saved, or null when the stored copy is current */
    private function maybeFetch(array $header): ?int
    {
        $id = (string) $header['uniquePaymentId'];
        $values = self::headerValues($header);
        $stored = Remittance::where('source_key', 'api:'.$id)->first();
        $current = $stored !== null && $stored->lines_fetched_at !== null && $stored->remittance_status === 'SUCCESSFUL'
            && $stored->remittance_status === $values['remittance_status'] && $stored->line_count === $values['line_count'];
        if ($current) {
            $stored->fill($values)->save();

            return null;
        }

        $lines = [];
        $nextToken = null;
        do {
            $body = $this->get(self::BASE.'/'.rawurlencode($id), array_filter(['marketplaceId' => self::marketplace(), 'nextTokenForLineItems' => $nextToken]));
            foreach ($body['remittanceItems'] ?? [] as $item) {
                $lines[] = self::lineValues($item);
            }
            $nextToken = $body['nextTokenForLineItems'] ?? null;
        } while ($nextToken !== null);

        $this->store->save($values, $lines);

        return count($lines);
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
            $response = $this->client->call('GET', $path, $query);
            if ($response['status'] === 200) {
                return $response['body'] ?? [];
            }
            if (($response['status'] === 429 || $response['status'] >= 500) && $attempt < self::ATTEMPTS) {
                Sleep::for(2 ** $attempt)->seconds();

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
