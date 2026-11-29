<?php

namespace App\Amazon\Ingestion;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Every Amazon pull goes through here (build spec 6.1; Phase 1 plan, section 3):
 *
 *  1. an `amazon_report_requests` row, status queued
 *  2. the request, sent through the Fetcher; Amazon's ids saved
 *  3. the whole document stored gzipped and unchanged, with its SHA-256
 *  4. validation: parses, ASIN present, currency CAD, dates inside the
 *     window, the period length asked for
 *  5. coverage per period in `amazon_ingestion_coverage`
 *  6. comparison with the last published pull of the same period: an
 *     unexplained change over the threshold is quarantined, not published
 *  7. each period published in one transaction
 *  8. changed values appended to `amazon_fact_revisions` (FactWriter)
 *  9. only then is the period complete (or provisional, when recent)
 *
 * Missing, zero and not applicable stay apart: a failed, timed-out or
 * document-less request records `missing` for its periods and writes no
 * facts.
 */
class IngestionPipeline
{
    public const RAW_DIR = 'amazon/raw';

    public function __construct(
        private readonly Fetcher $fetcher,
        private readonly FactWriter $writer,
    ) {}

    /**
     * Pulls one window from Amazon and ingests it.
     *
     * @return array{request_id: int, status: string, periods: array<string, string>, rows: int, error: ?string}
     */
    public function run(Source $source, Window $window): array
    {
        $requestId = $this->createRequest($source, $window, $source->system());

        if ($this->roleMissing($source)) {
            return $this->ingest($source, $window, $requestId, FetchResult::failed('role_missing', 'The probe found this account lacks the role for '.$source->capabilityKey().'.'));
        }

        DB::table('amazon_report_requests')->where('id', $requestId)->update(['status' => 'submitted', 'submitted_at' => now(), 'updated_at' => now()]);

        return $this->ingest($source, $window, $requestId, $this->fetcher->fetch($source->request($window)));
    }

    /**
     * Ingests what a fetch returned (or a saved document, see ingestFile).
     *
     * @return array{request_id: int, status: string, periods: array<string, string>, rows: int, error: ?string}
     */
    public function ingest(Source $source, Window $window, int $requestId, FetchResult $result): array
    {
        DB::table('amazon_report_requests')->where('id', $requestId)->update([
            'options_json' => json_encode($result->sent ?: null, JSON_UNESCAPED_SLASHES),
            'amazon_request_id' => $result->amazonRequestId,
            'document_id' => $result->documentId,
            'updated_at' => now(),
        ]);

        if ($result->status !== 'ok') {
            return $this->recordMissing($source, $window, $requestId, $result->status, $result->errorCode, $result->errorMessage);
        }

        $path = self::RAW_DIR.'/'.$source->key().'/'.now()->format('Y-m').'/'.$requestId.'.gz';
        Storage::disk('local')->put($path, gzencode($result->content));
        DB::table('amazon_report_requests')->where('id', $requestId)->update([
            'document_path' => $path,
            'document_sha256' => hash('sha256', $result->content),
            'updated_at' => now(),
        ]);

        return $this->process($source, $window, $requestId, $result->content);
    }

    /**
     * Ingests a document already on disk (the history grab), recording it in
     * the ledger like any other pull.
     *
     * @return array{request_id: int, status: string, periods: array<string, string>, rows: int, error: ?string}
     */
    public function ingestFile(Source $source, Window $window, string $path, string $system = 'history_grab'): array
    {
        $raw = Storage::disk('local')->get($path);
        if (! is_string($raw)) {
            throw new RuntimeException("No file at {$path}.");
        }
        $content = @gzdecode($raw);
        $content = $content === false ? $raw : $content;

        $requestId = $this->createRequest($source, $window, $system);
        DB::table('amazon_report_requests')->where('id', $requestId)->update([
            'document_path' => $path,
            'document_sha256' => hash('sha256', $content),
            'submitted_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->process($source, $window, $requestId, $content);
    }

    /**
     * Publishes a quarantined period from its stored document, once a person
     * has checked it (amazon:ingest-release).
     */
    public function release(int $coverageId, ?int $userId = null): void
    {
        $coverage = DB::table('amazon_ingestion_coverage')->find($coverageId);
        if ($coverage === null || $coverage->status !== 'quarantined') {
            throw new RuntimeException("Coverage #{$coverageId} is not quarantined.");
        }
        $request = DB::table('amazon_report_requests')->find($coverage->request_id);
        $source = SourceRegistry::get($request->source_key);
        $raw = $request->document_path ? Storage::disk('local')->get($request->document_path) : null;
        if (! is_string($raw)) {
            throw new RuntimeException("The document for request #{$request->id} is gone.");
        }
        $content = @gzdecode($raw);
        $content = $content === false ? $raw : $content;

        $rows = array_values(array_filter(
            $this->assignPeriods($source, Window::of($request->requested_from, $request->requested_to), $source->parse($content)),
            fn (array $row) => $row['period_start'] === substr((string) $coverage->period_start, 0, 10) && $this->rowProblem($source, Window::of($request->requested_from, $request->requested_to), $row) === null,
        ));
        $quality = $this->quality(substr((string) $coverage->period_end, 0, 10), (int) $coverage->invalid_row_count);

        DB::transaction(function () use ($source, $coverage, $rows, $request, $quality, $userId) {
            $source->publish(substr((string) $coverage->period_start, 0, 10), substr((string) $coverage->period_end, 0, 10), $rows, (int) $request->id, $quality, $this->writer);
            DB::table('amazon_ingestion_coverage')->where('id', $coverage->id)->update([
                'status' => $quality, 'published_at' => now(), 'released_at' => now(), 'released_by' => $userId,
                'reason' => mb_substr('Released after review. '.$coverage->reason, 0, 300),
            ]);
        });
    }

    public function createRequest(Source $source, Window $window, string $system): int
    {
        return (int) DB::table('amazon_report_requests')->insertGetId([
            'source_key' => $source->key(),
            'source_system' => $system,
            'report_type' => $source->reportType(),
            'requested_from' => $window->from(),
            'requested_to' => $window->to(),
            'requested_grain' => $source->grain(),
            'status' => 'queued',
            'parser_version' => $source->parserVersion(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{request_id: int, status: string, periods: array<string, string>, rows: int, error: ?string} */
    private function recordMissing(Source $source, Window $window, int $requestId, string $status, ?string $code, ?string $message): array
    {
        $reason = mb_substr(($status === 'empty' ? 'No document: ' : 'Request failed: ').($message ?? $code ?? 'unknown'), 0, 300);
        $periods = [];
        foreach ($source->periods($window) as [$start, $end]) {
            $this->coverage($source, $requestId, $start, $end, 'missing', $reason);
            $periods[$start] = 'missing';
        }

        DB::table('amazon_report_requests')->where('id', $requestId)->update([
            'status' => $status === 'empty' ? 'empty' : 'failed',
            'error_code' => $code ? mb_substr($code, 0, 60) : null,
            'error_message' => $message ? mb_substr($message, 0, 500) : null,
            'completed_at' => now(),
            'updated_at' => now(),
        ]);

        return ['request_id' => $requestId, 'status' => $status === 'empty' ? 'empty' : 'failed', 'periods' => $periods, 'rows' => 0, 'error' => $reason];
    }

    /** @return array{request_id: int, status: string, periods: array<string, string>, rows: int, error: ?string} */
    private function process(Source $source, Window $window, int $requestId, string $content): array
    {
        $params = IngestionParams::current();
        $parsed = $this->assignPeriods($source, $window, $source->parse($content));

        $noAsin = 0;
        $outside = 0;
        $byPeriod = [];
        $invalidByPeriod = [];
        foreach ($parsed as $row) {
            if (($row['asin'] ?? null) === null || $row['asin'] === '') {
                $noAsin++;

                continue;
            }
            $problem = $this->rowProblem($source, $window, $row);
            if ($problem === 'outside') {
                $outside++;
            } elseif ($problem !== null) {
                $invalidByPeriod[$row['period_start']] = ($invalidByPeriod[$row['period_start']] ?? 0) + 1;
            } else {
                $byPeriod[$row['period_start']][] = $row;
            }
        }

        $validTotal = array_sum(array_map('count', $byPeriod));
        $periods = [];
        foreach ($source->periods($window) as [$start, $end]) {
            $rows = $byPeriod[$start] ?? [];
            $invalid = $invalidByPeriod[$start] ?? 0;
            $periods[$start] = $this->processPeriod($source, $requestId, $start, $end, $rows, $invalid, $validTotal, $params);
        }

        $notes = array_filter([
            $noAsin > 0 ? "{$noAsin} row(s) had no ASIN" : null,
            $outside > 0 ? "{$outside} row(s) were outside the window or the wrong period length" : null,
        ]);
        DB::table('amazon_report_requests')->where('id', $requestId)->update([
            'status' => 'done',
            'row_count' => count($parsed),
            'error_message' => $notes === [] ? null : implode('; ', $notes).'.',
            'completed_at' => now(),
            'updated_at' => now(),
        ]);

        return ['request_id' => $requestId, 'status' => 'done', 'periods' => $periods, 'rows' => $validTotal, 'error' => null];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function processPeriod(Source $source, int $requestId, string $start, string $end, array $rows, int $invalid, int $validTotal, IngestionParams $params): string
    {
        $asins = count(array_unique(array_column($rows, 'asin')));
        $counts = ['observed_asins' => $asins, 'valid_row_count' => count($rows), 'invalid_row_count' => $invalid];

        if ($rows === []) {
            if ($invalid > 0) {
                $this->coverage($source, $requestId, $start, $end, 'quarantined', "Every row for this period failed validation ({$invalid}).", $counts);

                return 'quarantined';
            }
            if ($validTotal > 0) {
                // Other periods in the same document have rows: Amazon left this one out.
                $this->coverage($source, $requestId, $start, $end, 'missing', 'Amazon sent no rows for this period.', $counts);

                return 'missing';
            }
            $hadRows = DB::table('amazon_ingestion_coverage')->where('metric_family', $source->family())->where('valid_row_count', '>', 0)->exists();
            if ($hadRows) {
                $this->coverage($source, $requestId, $start, $end, 'quarantined', 'No rows, though earlier pulls of this data had rows.', $counts);

                return 'quarantined';
            }
            $this->coverage($source, $requestId, $start, $end, 'complete', 'No rows: this data has never had any.', $counts, published: true);

            return 'complete';
        }

        $units = null;
        if ($source->unitsField() !== null) {
            $units = 0.0;
            foreach ($rows as $row) {
                $units += (float) ($row['values'][$source->unitsField()] ?? 0);
            }
            $previous = DB::table('amazon_ingestion_coverage')->where('metric_family', $source->family())
                ->where('period_start', $start)->whereNotNull('published_at')->whereNotNull('units_total')
                ->orderByDesc('id')->first();
            if ($previous !== null && abs((float) $previous->units_total) >= $params->quarantineMinUnits) {
                $change = abs($units - (float) $previous->units_total) / abs((float) $previous->units_total) * 100;
                if ($change > $params->quarantineChangePct) {
                    $this->coverage($source, $requestId, $start, $end, 'quarantined', sprintf('Units changed %.1f%% from the last published pull (%s to %s).', $change, self::n($previous->units_total), self::n($units)), $counts + ['units_total' => $units]);

                    return 'quarantined';
                }
            }
        }

        $quality = $this->quality($end, $invalid);
        DB::transaction(function () use ($source, $start, $end, $rows, $requestId, $quality, $counts, $units, $invalid) {
            $source->publish($start, $end, $rows, $requestId, $quality, $this->writer);
            $this->coverage($source, $requestId, $start, $end, $quality, $invalid > 0 ? "{$invalid} row(s) failed validation." : null, $counts + ['units_total' => $units], published: true);
        });

        return $quality;
    }

    private function quality(string $periodEnd, int $invalid): string
    {
        if ($invalid > 0) {
            return 'partial';
        }
        $provisionalFrom = CarbonImmutable::today()->subDays(IngestionParams::current()->provisionalDays)->format('Y-m-d');

        return $periodEnd >= $provisionalFrom ? 'provisional' : 'complete';
    }

    /**
     * Snapshot rows all belong to the pull's day; dated rows keep their own dates.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function assignPeriods(Source $source, Window $window, array $rows): array
    {
        if ($source->grain() !== Source::SNAPSHOT) {
            return $rows;
        }

        return array_map(fn (array $row) => ['period_start' => $window->to(), 'period_end' => $window->to()] + $row, $rows);
    }

    /** null when the row is fine; 'outside' when its dates don't fit; otherwise the problem. */
    private function rowProblem(Source $source, Window $window, array $row): ?string
    {
        if ($source->grain() !== Source::SNAPSHOT) {
            $start = $row['period_start'] ?? null;
            $end = $row['period_end'] ?? null;
            if ($start === null || $end === null || $start < $window->from() || $end > $window->to()) {
                return 'outside';
            }
            $expectedEnd = $source->grain() === Source::DAY ? $start : CarbonImmutable::parse($start)->addDays(6)->format('Y-m-d');
            if ($end !== $expectedEnd || ($source->grain() === Source::WEEK && ! CarbonImmutable::parse($start)->isSunday())) {
                return 'outside';
            }
        }
        $currency = $row['currency'] ?? null;
        if ($currency !== null && $currency !== 'CAD') {
            return 'currency';
        }

        return null;
    }

    /** @param  array<string, mixed>  $counts */
    private function coverage(Source $source, int $requestId, string $start, string $end, string $status, ?string $reason, array $counts = [], bool $published = false): void
    {
        DB::table('amazon_ingestion_coverage')->insert([
            'request_id' => $requestId,
            'metric_family' => $source->family(),
            'period_start' => $start,
            'period_end' => $end,
            'expected_grain' => $source->grain(),
            'observed_asins' => $counts['observed_asins'] ?? 0,
            'valid_row_count' => $counts['valid_row_count'] ?? 0,
            'invalid_row_count' => $counts['invalid_row_count'] ?? 0,
            'status' => $status,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 300),
            'units_total' => $counts['units_total'] ?? null,
            'validated_at' => now(),
            'published_at' => $published ? now() : null,
        ]);
    }

    private function roleMissing(Source $source): bool
    {
        return $source->capabilityKey() !== null
            && DB::table('amazon_capabilities')->where('key', $source->capabilityKey())->value('status') === 'role_missing';
    }

    private static function n(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
