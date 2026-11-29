<?php

namespace App\Legacy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Copies the Amazon.ca Price Monitor's scans from the old app (Phase 2 plan,
 * step 2). The old app keeps scanning until the end of Phase 3 (decision
 * 2026-11-29), so this runs hourly and Pricing Intelligence reads the copy.
 * Safe to run again; the old app's data wins.
 *
 * - scan_runs: every row upserted on its ID, with source = old_app. A few
 *   hundred rows, and a run's status and counts change during its day.
 *   This app's own runs (source = new_app) are never touched.
 * - price_checks -> price_observations, IDs kept, source = old_app. The old
 *   app only ever inserts checks, so by default only rows past the highest
 *   ID already copied are read; --full reads them all again.
 *   Each old row's status is split by its seller column, which held the
 *   reason when there was no price (spec 10.1, Appendix B):
 *     price          -> ok
 *     "Fetch failed" -> fetch_failed
 *     "Unavailable"  -> unavailable
 *     "Bot check"    -> blocked
 *     "No buy box"   -> no_offer (the old parser also put "temporarily out
 *                       of stock" here, so some of these were unavailable;
 *                       the old data can't tell them apart)
 *   The old status is kept as `evaluation`, and blocked as status blocked, so
 *   every old column can be rebuilt from the copy (compare:price-monitor).
 * - the two alert tables: an exact copy (TableMirror).
 *
 * Reports counts only.
 */
final class PriceMonitorImporter
{
    private const CHUNK = 2000;

    public const SCAN_RUNS = ['id', 'run_date', 'status', 'total_items', 'done_items', 'consecutive_blocks', 'note', 'started_at', 'completed_at', 'last_ran_at'];

    public const PRICE_CHECKS = ['id', 'scan_run_id', 'product_id', 'province_code', 'checked_at', 'price', 'page_list_price', 'seller', 'blocked', 'delivery_text', 'delivery_days', 'discount_pct', 'over_cost_pct', 'status'];

    public const ALERTS = [
        'price_monitor_alert_recipients' => ['id', 'email', 'created_at', 'updated_at'],
        'price_monitor_alert_settings' => ['id', 'categories', 'created_at', 'updated_at'],
    ];

    public function __construct(
        private readonly ConnectionInterface $legacy,
        private readonly ConnectionInterface $db,
        private readonly int $pauseMilliseconds = 250,
    ) {}

    public static function make(): self
    {
        return new self(DB::connection('legacy'), DB::connection());
    }

    /** @return array<string, array{read: int, new: int, updated: int, removed: int}> */
    public function run(bool $dryRun = false, bool $full = false): array
    {
        $report = [];
        $this->db->beginTransaction();

        try {
            $report['scan_runs'] = $this->scanRuns();
            $report['price_checks -> price_observations'] = $this->observations($full);
            $report += (new TableMirror($this->legacy, $this->db, $this->pauseMilliseconds))->mirror(self::ALERTS);
        } catch (\Throwable $e) {
            $this->db->rollBack();

            throw $e;
        }

        $dryRun ? $this->db->rollBack() : $this->db->commit();

        return $report;
    }

    /** The new status for one old price_checks row. */
    public static function statusFor(object|array $check): string
    {
        $check = (object) $check;

        return match (true) {
            (bool) $check->blocked || $check->status === 'blocked' || $check->seller === 'Bot check' => 'blocked',
            $check->price !== null => 'ok',
            $check->seller === 'Fetch failed' => 'fetch_failed',
            $check->seller === 'Unavailable' => 'unavailable',
            default => 'no_offer',
        };
    }

    /** @return array{read: int, new: int, updated: int, removed: int} */
    private function scanRuns(): array
    {
        $rows = $this->legacy->table('scan_runs')->select(self::SCAN_RUNS)->orderBy('id')->get();
        $existing = $this->db->table('scan_runs')->whereIn('id', $rows->pluck('id'))->count();

        foreach ($rows->chunk(self::CHUNK) as $chunk) {
            $this->db->table('scan_runs')->upsert(
                $chunk->map(fn ($row) => (array) $row + ['source' => 'old_app', 'tier' => null])->values()->all(),
                ['id'],
                [...array_values(array_diff(self::SCAN_RUNS, ['id'])), 'source', 'tier'],
            );
        }

        return ['read' => $rows->count(), 'new' => $rows->count() - $existing, 'updated' => $existing, 'removed' => 0];
    }

    /** @return array{read: int, new: int, updated: int, removed: int} */
    private function observations(bool $full): array
    {
        $report = ['read' => 0, 'new' => 0, 'updated' => 0, 'removed' => 0];
        $after = $full ? 0 : (int) $this->db->table('price_observations')->where('source', 'old_app')->max('id');
        $first = true;

        $this->legacy->table('price_checks')->select(self::PRICE_CHECKS)->where('id', '>', $after)
            ->chunkById(self::CHUNK, function (Collection $rows) use (&$report, &$first) {
                if (! $first && $this->pauseMilliseconds > 0) {
                    usleep($this->pauseMilliseconds * 1000);
                }
                $first = false;

                $existing = $this->db->table('price_observations')->whereIn('id', $rows->pluck('id'))->count();
                $this->db->table('price_observations')->upsert(
                    $rows->map(fn ($check) => self::observation($check))->all(),
                    ['id'],
                    ['scan_run_id', 'product_id', 'province_code', 'observed_at', 'source', 'status', 'evaluation', 'price', 'page_list_price', 'seller', 'delivery_text', 'delivery_days', 'discount_pct', 'over_cost_pct'],
                );

                $report['read'] += $rows->count();
                $report['updated'] += $existing;
                $report['new'] += $rows->count() - $existing;
            });

        return $report;
    }

    /** @return array<string, mixed> */
    private static function observation(object $check): array
    {
        return [
            'id' => $check->id,
            'scan_run_id' => $check->scan_run_id,
            'product_id' => $check->product_id,
            'province_code' => $check->province_code,
            'observed_at' => $check->checked_at,
            'source' => 'old_app',
            'status' => self::statusFor($check),
            'evaluation' => $check->status,
            'price' => $check->price,
            'page_list_price' => $check->page_list_price,
            'seller' => $check->seller,
            'delivery_text' => $check->delivery_text,
            'delivery_days' => $check->delivery_days,
            'discount_pct' => $check->discount_pct,
            'over_cost_pct' => $check->over_cost_pct,
        ];
    }

    /**
     * An observation copied from the old app, as the old price_checks row it
     * came from, for compare:price-monitor.
     *
     * @param  array<string, mixed>  $observation
     * @return array<string, mixed>
     */
    public static function asOldCheck(array $observation): array
    {
        return [
            'id' => $observation['id'],
            'scan_run_id' => $observation['scan_run_id'],
            'product_id' => $observation['product_id'],
            'province_code' => $observation['province_code'],
            'checked_at' => $observation['observed_at'],
            'price' => $observation['price'],
            'page_list_price' => $observation['page_list_price'],
            'seller' => $observation['seller'],
            'blocked' => $observation['status'] === 'blocked' ? 1 : 0,
            'delivery_text' => $observation['delivery_text'],
            'delivery_days' => $observation['delivery_days'],
            'discount_pct' => $observation['discount_pct'],
            'over_cost_pct' => $observation['over_cost_pct'],
            'status' => $observation['evaluation'],
        ];
    }
}
