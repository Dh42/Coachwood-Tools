<?php

namespace App\Notifications;

use App\Models\ScanRun;
use App\Services\PriceMonitor\Categorizer;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PriceMonitorNearCostAlertNotification extends Notification
{
    /**
     * @param  array<string, array<int, array{asin: string, sku: string, avg_price: ?float, cost: ?float}>>  $grouped
     *                                                                                                                 keyed by Categorizer category, each row deliberately just asin/sku/cost/avg — no product title,
     *                                                                                                                 so the recipients (who work off SKU/ASIN, not listing copy) get a shorter, denser email.
     */
    public function __construct(public ScanRun $run, public array $grouped) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            // Wider than the framework's stock 570px — this email lists
            // grouped ASIN/SKU/cost/price rows per category, which felt
            // cramped at the default width. Scoped to just this
            // notification; see resources/views/vendor/mail/html/themes/price-alert.css.
            ->theme('price-alert')
            ->subject('Amazon Price Alert')
            ->line('Products in the configured alert categories as of the '.$this->run->run_date->toDateString().' scan — average selling price is across every province that had a live offer, alongside the current cost price.');

        foreach ($this->grouped as $category => $rows) {
            $label = Categorizer::TREND_CATEGORIES[$category]['label'] ?? $category;
            $mail->line('**'.$label.'**');

            foreach ($rows as $p) {
                $avg = $p['avg_price'] !== null ? '$'.number_format($p['avg_price'], 2) : '—';
                $cost = $p['cost'] !== null ? '$'.number_format($p['cost'], 2) : '—';
                $mail->line("{$p['asin']} — {$p['sku']} — Cost: {$cost} — Avg. selling price: {$avg}");
            }
        }

        return $mail->action('View Pricing Intelligence', route('tools.pricing-intelligence.index'));
    }
}
