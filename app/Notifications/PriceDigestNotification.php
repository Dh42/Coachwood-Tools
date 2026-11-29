<?php

namespace App\Notifications;

use App\Services\PriceMonitor\Categorizer;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The daily price digest (spec 10.9; Phase 2 plan, step 7). Built by App\Pricing\Alerts\Digest. */
class PriceDigestNotification extends Notification
{
    /** @param  array<string, mixed>  $digest */
    public function __construct(public array $digest) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $d = $this->digest;
        $mail = (new MailMessage)
            ->theme('price-alert')
            ->subject('Amazon price digest: '.count($d['open']).' open price drop(s)')
            ->line(PriceEventsChangedNotification::runLine($d['run']));

        if ($d['run'] !== null && $d['run']['status'] !== 'complete' && $d['complete_run']) {
            $mail->line("The states below are from the last complete scan, {$d['complete_run']}.");
        }

        $mail->line('**Open price drops (all provinces)**');
        if ($d['open'] === []) {
            $mail->line('None.');
        }
        foreach ($d['open'] as $e) {
            $mail->line(sprintf('%s (%s): $%.2f to $%.2f, −%.1f%%, since %s (%d day(s)). %s', $e['title'], $e['asin'], $e['old'], $e['low'], $e['depth'], $e['since'], $e['days'], $e['match']));
        }

        foreach ($d['states'] as $cat => $rows) {
            $mail->line('**'.(Categorizer::TREND_CATEGORIES[$cat]['label'] ?? $cat).'**');
            foreach ($rows as $p) {
                $mail->line(sprintf('%s (%s%s): %d day(s) in a row', $p['title'], $p['asin'], $p['sku'] ? ', '.$p['sku'] : '', $p['days']));
            }
        }

        return $mail->line('Shadow digest while Pricing Intelligence runs beside the old app.')
            ->action('View Pricing Intelligence', route('tools.pricing-intelligence.index'));
    }
}
