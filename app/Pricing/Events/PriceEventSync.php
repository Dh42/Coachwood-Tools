<?php

namespace App\Pricing\Events;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps price_events in step with the observations (Phase 2 plan, step 4).
 *
 * For each product with observations it hasn't read yet (or every product,
 * on a rebuild), it replays the whole price history through
 * PriceEventDetector, then writes the result keyed by (product, scope, first
 * time the new price was seen): same key, same row, so an event keeps its ID
 * as it deepens and closes. Events the replay no longer finds are removed.
 * A product's history is a few hundred points a year, so a full replay is
 * cheap and always agrees with a rebuild.
 *
 * Series: Amazon.ca's own price (status ok, seller Amazon.ca) per province,
 * and ALL, from each scan that saw at least two provinces, at the highest
 * province price: ALL only falls when every province fell.
 *
 * Each event's attribution (step 7) is worked out again on every pass.
 *
 * Returns what changed, for the change-based alerts (step 7).
 */
final class PriceEventSync
{
    public const AMAZON = 'Amazon.ca';

    /**
     * @return array{products: int, events: int, changes: list<array{type: string, event_id: int}>}
     */
    public function run(bool $all = false): array
    {
        $params = PriceEventParams::current();
        $latest = DB::table('price_observations')->groupBy('product_id')->selectRaw('product_id, max(id) as last_id')->pluck('last_id', 'product_id');
        $done = $all ? collect() : DB::table('price_event_progress')->pluck('last_observation_id', 'product_id');

        $products = $latest->filter(fn ($lastId, $productId) => (int) ($done[$productId] ?? 0) < (int) $lastId)->keys();
        $changes = [];
        $count = 0;

        foreach ($products->chunk(20) as $chunk) {
            DB::transaction(function () use ($chunk, $params, $latest, &$changes, &$count) {
                foreach ($chunk as $productId) {
                    $events = [];
                    foreach ($this->series((int) $productId) as $scope => $points) {
                        foreach (PriceEventDetector::detect($points, $params) as $event) {
                            $events[] = $event + ['province_scope' => $scope];
                        }
                    }
                    $changes = [...$changes, ...$this->save((int) $productId, $events, $params)];
                    $count += count($events);

                    DB::table('price_event_progress')->upsert(
                        [['product_id' => $productId, 'last_observation_id' => $latest[$productId], 'processed_at' => now()]],
                        ['product_id'], ['last_observation_id', 'processed_at'],
                    );
                }
            });
        }

        return ['products' => $products->count(), 'events' => $count, 'changes' => $changes];
    }

    /** @return array<string, list<array{at: string, price: float}>> */
    private function series(int $productId): array
    {
        $rows = DB::table('price_observations')
            ->where('product_id', $productId)->where('status', 'ok')->where('seller', self::AMAZON)->whereNotNull('price')
            ->orderBy('observed_at')->orderBy('id')
            ->get(['scan_run_id', 'province_code', 'observed_at', 'price']);

        $series = [];
        foreach ($rows as $row) {
            $series[$row->province_code][] = ['at' => self::time($row->observed_at), 'price' => (float) $row->price];
        }

        $all = [];
        foreach ($rows->groupBy('scan_run_id') as $run) {
            if ($run->pluck('province_code')->unique()->count() >= 2) {
                $all[] = ['at' => self::time($run->max('observed_at')), 'price' => (float) $run->max('price')];
            }
        }
        usort($all, fn ($a, $b) => strcmp($a['at'], $b['at']));
        if ($all !== []) {
            $series['ALL'] = $all;
        }

        return $series;
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<array{type: string, event_id: int}>
     */
    private function save(int $productId, array $events, PriceEventParams $params): array
    {
        $key = fn ($scope, $first) => $scope.'|'.self::time($first);
        /** @var Collection<string, object> $before */
        $before = DB::table('price_events')->where('product_id', $productId)->get()
            ->keyBy(fn ($row) => $key($row->province_scope, $row->first_new_observed_at));

        $changes = [];
        $kept = [];
        foreach ($events as $event) {
            $k = $key($event['province_scope'], $event['first_new_observed_at']);
            $kept[$k] = true;
            $values = [
                'product_id' => $productId,
                'province_scope' => $event['province_scope'],
                'last_old_observed_at' => $event['last_old_observed_at'],
                'first_new_observed_at' => $event['first_new_observed_at'],
                'deepest_observed_at' => $event['deepest_observed_at'],
                'last_observed_at' => $event['last_observed_at'],
                'ended_at' => $event['ended_at'],
                'old_price' => $event['old_price'],
                'median_30d' => round($event['median_30d'], 2),
                'new_price' => $event['new_price'],
                'current_price' => $event['current_price'],
                'depth_pct' => $event['depth_pct'],
                'vs_30d_median_pct' => $event['vs_30d_median_pct'],
                'opened_by' => $event['opened_by'],
                'alert' => $event['alert'],
                'status' => $event['status'],
                'close_reason' => $event['close_reason'],
                'algorithm_version' => PriceEventDetector::VERSION,
                'params_id' => $params->id,
                'updated_at' => now(),
            ];

            $old = $before[$k] ?? null;
            if ($old === null) {
                $id = DB::table('price_events')->insertGetId($values + ['created_at' => now()]);
                $changes[] = ['type' => 'opened', 'event_id' => $id];
                if ($values['status'] === 'closed') {
                    $changes[] = ['type' => 'closed', 'event_id' => $id];
                }

                continue;
            }

            DB::table('price_events')->where('id', $old->id)->update($values);
            if ((float) $values['new_price'] < (float) $old->new_price) {
                $changes[] = ['type' => 'deepened', 'event_id' => (int) $old->id];
            }
            if ($old->status === 'open' && $values['status'] === 'closed') {
                $changes[] = ['type' => 'closed', 'event_id' => (int) $old->id];
            }
        }

        $gone = $before->reject(fn ($row, $k) => isset($kept[$k]))->pluck('id');
        if ($gone->isNotEmpty()) {
            DB::table('price_events')->whereIn('id', $gone)->delete();
        }

        // What each event may have matched (step 7), from the evidence there is now.
        foreach (DB::table('price_events')->where('product_id', $productId)->get() as $event) {
            $attribution = Attribution::for($event, $params);
            DB::table('price_events')->where('id', $event->id)->update([
                'classification' => $attribution['classification'],
                'candidates_json' => json_encode($attribution['candidates']),
                'attribution_version' => $attribution['version'],
            ]);
        }

        return $changes;
    }

    /** Date-times as the same text whatever the database returns. */
    private static function time(mixed $value): string
    {
        return substr((string) $value, 0, 19);
    }
}
