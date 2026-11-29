<?php

namespace App\Pricing\Events;

use Carbon\CarbonImmutable;

/**
 * Finds price events in one price series (spec 10.7; Phase 2 plan, step 4).
 * A price event is one sustained drop in Amazon's own price. Pure: no
 * database, so a replay of the same points gives the same events.
 *
 * Walking the points in time order:
 * - Open when the price falls by at least log_drop_pct against the previous
 *   point or against the median of the points in the window before it, and
 *   is below that median by more than close_within_pct (so a return from a
 *   brief spike isn't a drop).
 *   Store the interval: the last time the old price was seen and the first
 *   time the new one was.
 * - Alert when the fall was at least alert_drop_24h_pct from a point no more
 *   than 24 hours earlier, or at least alert_median_pct below the median.
 * - Deepen when the price falls below the event's lowest so far.
 * - Close when the price is back within close_within_pct of the median
 *   before the event ("recovered"), or once the event is max_age_days old.
 *   A closed event lets a new one open from the next point.
 *
 * The caller passes only prices that count: Amazon.ca's own, read from a
 * page (status ok). A failed fetch or another seller's price is never a
 * change.
 */
final class PriceEventDetector
{
    public const VERSION = 'v1';

    /**
     * @param  list<array{at: string, price: float}>  $points  in time order
     * @return list<array<string, mixed>> events, oldest first
     */
    public static function detect(array $points, PriceEventParams $params): array
    {
        $events = [];
        $open = null;
        $window = []; // points before the current one, inside the median window

        foreach ($points as $i => $point) {
            $at = CarbonImmutable::parse($point['at']);
            $price = (float) $point['price'];
            $previous = $points[$i - 1] ?? null;

            $window = array_values(array_filter($window, fn (array $p) => $at->diffInDays(CarbonImmutable::parse($p['at']), true) <= $params->medianWindowDays));
            $median = self::median(array_column($window, 'price'));

            if ($open !== null) {
                $open['last_observed_at'] = $point['at'];
                $open['current_price'] = $price;

                if ($price < $open['new_price']) {
                    $open['new_price'] = $price;
                    $open['deepest_observed_at'] = $point['at'];
                    $open = self::measure($open, $params, $previous);
                }

                $recovered = $price >= $open['median_30d'] * (1 - $params->closeWithinPct / 100);
                $tooOld = CarbonImmutable::parse($open['first_new_observed_at'])->diffInDays($at, true) >= $params->maxAgeDays;
                if ($recovered || $tooOld) {
                    $open['status'] = 'closed';
                    $open['ended_at'] = $point['at'];
                    $open['close_reason'] = $recovered ? 'recovered' : 'max_age';
                    $events[] = $open;
                    $open = null;
                }
            } elseif ($previous !== null && $median !== null) {
                $old = (float) $previous['price'];
                $fromPrevious = $old > 0 ? ($old - $price) / $old * 100 : 0;
                $fromMedian = $median > 0 ? ($median - $price) / $median * 100 : 0;

                // A price back down after a brief spike is not a drop: the new
                // price must also be below the median by more than the close
                // band, or the event would count as recovered at once.
                $belowMedian = $price < $median * (1 - $params->closeWithinPct / 100);

                if ($belowMedian && max($fromPrevious, $fromMedian) >= $params->logDropPct) {
                    $open = self::measure([
                        'last_old_observed_at' => $previous['at'],
                        'first_new_observed_at' => $point['at'],
                        'deepest_observed_at' => $point['at'],
                        'last_observed_at' => $point['at'],
                        'ended_at' => null,
                        'old_price' => $old,
                        'median_30d' => $median,
                        'new_price' => $price,
                        'current_price' => $price,
                        'opened_by' => $fromPrevious >= $params->logDropPct ? 'previous' : 'median',
                        'alert' => false,
                        'status' => 'open',
                        'close_reason' => null,
                    ], $params, $previous);
                }
            }

            $window[] = $point;
        }

        if ($open !== null) {
            $events[] = $open;
        }

        return $events;
    }

    /**
     * Depth, the gap to the median and the alert flag, for the event's lowest
     * price. An alert, once raised, stays raised.
     *
     * @param  array<string, mixed>  $event
     * @param  ?array{at: string, price: float}  $previous  the point before the one that set the lowest price
     * @return array<string, mixed>
     */
    private static function measure(array $event, PriceEventParams $params, ?array $previous): array
    {
        $low = $event['new_price'];
        $event['depth_pct'] = round(($event['old_price'] - $low) / $event['old_price'] * 100, 1);
        $event['vs_30d_median_pct'] = round(($event['median_30d'] - $low) / $event['median_30d'] * 100, 1);

        $within24h = $previous !== null
            && CarbonImmutable::parse($previous['at'])->diffInHours(CarbonImmutable::parse($event['deepest_observed_at']), true) <= 24;
        $fastFall = $previous !== null ? ((float) $previous['price'] - $low) / (float) $previous['price'] * 100 : 0;

        $event['alert'] = $event['alert']
            || ($within24h && $fastFall >= $params->alertDrop24hPct)
            || $event['vs_30d_median_pct'] >= $params->alertMedianPct;

        return $event;
    }

    /** @param  list<float>  $prices */
    private static function median(array $prices): ?float
    {
        if ($prices === []) {
            return null;
        }
        sort($prices);
        $n = count($prices);

        return $n % 2 === 1 ? $prices[intdiv($n, 2)] : ($prices[$n / 2 - 1] + $prices[$n / 2]) / 2;
    }
}
