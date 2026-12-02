<?php

namespace App\Notifications;

use App\Incidents\RuleSet;
use App\Models\Incident;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/** The daily Control Centre digest (spec 11.4). Built by App\Incidents\Digest. */
class ControlCentreDigestNotification extends Notification
{
    /** @param  array{new: Collection<int, Incident>, worsened: Collection<int, Incident>}  $digest */
    public function __construct(public array $digest, public bool $test = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $labels = RuleSet::labels();
        $mail = (new MailMessage)
            ->subject(($this->test ? '[Test] ' : '').sprintf('Control Centre: %d new, %d worsened', $this->digest['new']->count(), $this->digest['worsened']->count()));
        if ($this->test) {
            $mail->line('A test: this is what today\'s digest would contain. Nothing was marked as sent.');
        }
        foreach (['new' => 'New', 'worsened' => 'Worsened'] as $key => $heading) {
            $mail->line("**{$heading}**");
            if ($this->digest[$key]->isEmpty()) {
                $mail->line('None.');
            }
            foreach ($this->digest[$key] as $incident) {
                $mail->line(self::line($incident, $labels));
            }
        }

        return $mail->action('Open the Control Centre', route('tools.control-centre.index'));
    }

    /** @param  array<string, string>  $labels */
    public static function line(Incident $incident, array $labels): string
    {
        $what = $incident->product ? $incident->product->title.' ('.$incident->asin.')' : str_replace(['subject:', 'feed:'], '', $incident->subject_key);
        $money = $incident->weighted_exposure !== null ? ', $'.number_format($incident->weighted_exposure).' exposed'
            : ($incident->gross_at_risk !== null ? ', $'.number_format($incident->gross_at_risk).' of sales at risk' : '');
        $summary = $incident->signals->whereNull('cleared_at')->first()?->summary ?? $incident->signals->first()?->summary;

        return sprintf('%s: %s%s. %s', $labels[$incident->primary_type] ?? $incident->primary_type, $what, $money, $summary);
    }
}
