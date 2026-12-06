<?php

namespace App\Pricing\Alerts;

use App\Notifications\PriceEventsChangedNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends the change-based price alert (spec 10.9; Phase 2 plan, step 7) for
 * what pricing:events changed: alert-level events across all provinces that
 * opened, dropped further or came back. Province-only events and drops below
 * the alert thresholds are on the events page and in the digest, not here.
 *
 * Only changes from the last 48 hours are sent, so a first run or a replay
 * of the history never emails old events.
 */
final class EventAlerts
{
    public const RECENT_HOURS = 48;

    /**
     * @param  list<array{type: string, event_id: int}>  $changes
     * @return int how many changes were emailed
     */
    public static function send(array $changes): int
    {
        $ids = array_unique(array_column($changes, 'event_id'));
        if ($ids === []) {
            return 0;
        }

        $events = DB::table('price_events')->join('products', 'products.id', '=', 'price_events.product_id')
            ->whereIn('price_events.id', $ids)->where('price_events.province_scope', 'ALL')->where('price_events.alert', true)
            ->get(['price_events.*', 'products.title', 'products.asin'])->keyBy('id');
        $since = now()->subHours(self::RECENT_HOURS);

        $rows = [];
        foreach ($changes as $change) {
            $e = $events[$change['event_id']] ?? null;
            $when = match ($change['type']) {
                'opened' => $e?->first_new_observed_at,
                'deepened' => $e?->deepest_observed_at,
                default => $e?->ended_at,
            };
            if ($e === null || $when === null || CarbonImmutable::parse($when)->lt($since)) {
                continue;
            }
            $rows[] = [
                'type' => $change['type'],
                'title' => $e->title,
                'asin' => $e->asin,
                'old' => (float) $e->old_price,
                'low' => (float) $e->new_price,
                'depth' => (float) $e->depth_pct,
                'vs_median' => (float) $e->vs_30d_median_pct,
                'first_new' => CarbonImmutable::parse($e->first_new_observed_at)->format('M j H:i'),
                'ended' => $e->ended_at ? CarbonImmutable::parse($e->ended_at)->format('M j H:i') : null,
                'match' => self::matchLine($e),
                'event_id' => (int) $e->id,
                'product_id' => (int) $e->product_id,
            ];
        }

        $to = Recipients::emails();
        if ($rows === [] || $to === []) {
            return 0;
        }

        try {
            Notification::route('mail', $to)->notify(new PriceEventsChangedNotification($rows, self::latestRun()));
        } catch (Throwable $e) {
            Log::error('Pricing: the price change alert could not be sent', ['message' => $e->getMessage()]);

            return 0;
        }

        return count($rows);
    }

    /** "Consistent with ..." in words, from the event's attribution. Never "caused by". */
    public static function matchLine(object $event): string
    {
        $candidates = collect(json_decode((string) $event->candidates_json, true) ?: [])->filter(fn ($c) => ($c['strength'] ?? null) !== null);
        if ($candidates->isEmpty()) {
            return 'No match found among the evidence collected.';
        }

        return 'Consistent with: '.$candidates->map(fn (array $c) => match ($c['type']) {
            'promotion' => trim(implode(', ', array_filter([$c['evidence']['deal_badge'] ?? null, $c['evidence']['coupon'] ?? null, $c['evidence']['promotion'] ?? null]))).' on Amazon\'s page',
            'other_seller' => sprintf('another seller (%s) at $%.2f', $c['evidence']['seller_id'] ?? $c['evidence']['seller'] ?? '?', $c['evidence']['price'] ?? 0),
            'funded_promotion' => trim(($c['evidence']['name'] ?? 'a promotion').' in Amazon\'s '.($c['evidence']['source'] ?? 'records')),
            'retailer_price' => sprintf('%s at $%.2f', $c['evidence']['retailer'] ?? 'a retailer', $c['evidence']['price'] ?? 0),
            'retailer_pack' => sprintf('%s at $%.2f per Amazon pack (pack ratio %s)', $c['evidence']['retailer'] ?? 'a retailer', $c['evidence']['per_amazon_pack'] ?? 0, $c['evidence']['pack_ratio'] ?? '?'),
            'aged_inventory' => sprintf('aged stock at Amazon (%s%% of on hand over 90 days)', $c['evidence']['aged_share_pct'] ?? '?'),
            default => $c['type'],
        }.' ('.$c['strength'].')')->implode('; ').'.';
    }

    /** @return array{date: string, status: string, done: int, total: int}|null */
    public static function latestRun(): ?array
    {
        $run = DB::table('scan_runs')->orderByDesc('run_date')->orderByDesc('id')->first();

        return $run === null ? null : [
            'date' => substr((string) $run->run_date, 0, 10), 'status' => $run->status,
            'done' => (int) $run->done_items, 'total' => (int) $run->total_items,
        ];
    }
}
