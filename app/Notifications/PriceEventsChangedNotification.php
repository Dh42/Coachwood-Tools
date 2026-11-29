<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Change-based price alert (spec 10.9; Phase 2 plan, step 7): sent when an
 * alert-level price event across all provinces opens, deepens or closes.
 * Says which scan it used, and whether that scan was complete.
 */
class PriceEventsChangedNotification extends Notification
{
    /**
     * @param  list<array{type: string, title: string, asin: string, old: float, low: float, depth: float, vs_median: float, first_new: string, ended: ?string, match: string, event_id: int, product_id: int}>  $changes
     * @param  array{date: string, status: string, done: int, total: int}|null  $run
     */
    public function __construct(public array $changes, public ?array $run) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $counts = collect($this->changes)->countBy('type');
        $mail = (new MailMessage)
            ->theme('price-alert')
            ->subject(sprintf('Amazon price changes: %d opened, %d deeper, %d back', $counts['opened'] ?? 0, $counts['deepened'] ?? 0, $counts['closed'] ?? 0))
            ->line(self::runLine($this->run));

        foreach (['opened' => 'New price drops', 'deepened' => 'Dropped further', 'closed' => 'Back to their usual price'] as $type => $heading) {
            $rows = array_filter($this->changes, fn ($c) => $c['type'] === $type);
            if ($rows === []) {
                continue;
            }
            $mail->line('**'.$heading.'**');
            foreach ($rows as $c) {
                $mail->line(sprintf('%s (%s): $%.2f to $%.2f, −%.1f%% (−%.1f%% vs 30-day median), from %s%s. %s',
                    $c['title'], $c['asin'], $c['old'], $c['low'], $c['depth'], $c['vs_median'], $c['first_new'],
                    $c['ended'] ? ', back '.$c['ended'] : '', $c['match']));
            }
        }

        return $mail->line('Shadow alert while Pricing Intelligence runs beside the old app.')
            ->action('View price events', route('tools.pricing-intelligence.events.index', ['status' => 'all']));
    }

    /** @param  array{date: string, status: string, done: int, total: int}|null  $run */
    public static function runLine(?array $run): string
    {
        if ($run === null) {
            return 'No scan has run yet.';
        }

        return $run['status'] === 'complete'
            ? "From the scan of {$run['date']}, complete ({$run['total']} checks)."
            : "From the scan of {$run['date']}, which is NOT complete ({$run['status']}, {$run['done']} of {$run['total']} checks): some products may be missing.";
    }
}
