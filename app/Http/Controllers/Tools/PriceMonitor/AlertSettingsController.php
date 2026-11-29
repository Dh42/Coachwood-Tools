<?php

namespace App\Http\Controllers\Tools\PriceMonitor;

use App\Console\Commands\PriceMonitorNearCostAlertCommand;
use App\Http\Controllers\Controller;
use App\Models\PriceMonitorAlertRecipient;
use App\Models\PriceMonitorAlertSetting;
use App\Models\ScheduledTask;
use App\Notifications\PriceMonitorNearCostAlertNotification;
use App\Services\PriceMonitor\AlertMatcher;
use App\Services\PriceMonitor\Categorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AlertSettingsController extends Controller
{
    // Read from the command's own $signature rather than a second hardcoded
    // string — this and the scheduled_tasks.command column can't drift apart.
    private static function commandSignature(): string
    {
        return (new PriceMonitorNearCostAlertCommand)->getName();
    }

    public function index(): View
    {
        return view('tools.pricing-intelligence.alert-settings', [
            'recipients' => PriceMonitorAlertRecipient::orderBy('email')->get(),
            'setting' => PriceMonitorAlertSetting::current(),
            'categoryOptions' => Categorizer::TREND_CATEGORIES,
            'task' => $this->scheduledTask(),
        ]);
    }

    public function storeRecipient(Request $request): RedirectResponse
    {
        // Normalized before validation, same reasoning as the Google Sign-In
        // domain list: the uniqueness check should operate on the exact
        // value that will be stored, not rely on the DB's collation.
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('price_monitor_alert_recipients', 'email')],
        ]);

        PriceMonitorAlertRecipient::create($validated);

        activity('tool.pricing-intelligence')
            ->causedBy($request->user())
            ->withProperties($validated)
            ->log('Price alert recipient added');

        return redirect()->route('tools.pricing-intelligence.alert-settings.index')->with('status', 'Recipient added.');
    }

    public function destroyRecipient(Request $request, PriceMonitorAlertRecipient $recipient): RedirectResponse
    {
        $email = $recipient->email;
        $recipient->delete();

        activity('tool.pricing-intelligence')
            ->causedBy($request->user())
            ->withProperties(['email' => $email])
            ->log('Price alert recipient removed');

        return redirect()->route('tools.pricing-intelligence.alert-settings.index')->with('status', 'Recipient removed.');
    }

    public function updateCategories(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'categories' => ['array'],
            'categories.*' => [Rule::in(array_keys(Categorizer::TREND_CATEGORIES))],
        ]);
        $categories = $validated['categories'] ?? [];

        $setting = PriceMonitorAlertSetting::query()->orderBy('id')->first();
        if ($setting) {
            $setting->update(['categories' => $categories]);
        } else {
            PriceMonitorAlertSetting::create(['categories' => $categories]);
        }

        activity('tool.pricing-intelligence')
            ->causedBy($request->user())
            ->withProperties(['categories' => $categories])
            ->log('Price alert categories updated');

        return redirect()->route('tools.pricing-intelligence.alert-settings.index')->with('status', 'Alert categories updated.');
    }

    /**
     * Updates the send time by rewriting the underlying scheduled_tasks row's
     * cron_expression/timezone — the same fields Admin > Scheduler edits
     * directly as raw cron, just exposed here as a plain time picker scoped
     * to this one task, so nobody configuring this alert needs to know cron
     * syntax. `command` itself is never touched (not mass-assignable on the
     * model at all, same protection Admin > Scheduler relies on).
     */
    public function updateSchedule(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'send_time' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'timezone'],
        ]);

        [$hour, $minute] = explode(':', $validated['send_time']);

        $task = $this->scheduledTask();
        $task->update([
            'cron_expression' => "{$minute} {$hour} * * *",
            'timezone' => $validated['timezone'],
        ]);

        activity('tool.pricing-intelligence')
            ->causedBy($request->user())
            ->performedOn($task)
            ->withProperties(['send_time' => $validated['send_time'], 'timezone' => $validated['timezone']])
            ->log('Price alert send time updated');

        return redirect()->route('tools.pricing-intelligence.alert-settings.index')->with('status', 'Send time updated.');
    }

    /**
     * Sends the exact email a real run would produce right now — same
     * AlertMatcher call the scheduled command itself uses — to one ad-hoc
     * address, without touching the configured recipient list or requiring
     * anything be added to it first.
     */
    public function sendTest(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'test_email' => ['required', 'email'],
        ]);

        $run = AlertMatcher::latestCompletedRun();
        if (! $run) {
            return redirect()->route('tools.pricing-intelligence.alert-settings.index')
                ->with('status', 'No completed scan run yet — nothing to send.');
        }

        $categories = PriceMonitorAlertSetting::current()->categories ?? [];
        if (empty($categories)) {
            return redirect()->route('tools.pricing-intelligence.alert-settings.index')
                ->with('status', 'No categories are checked — nothing would be sent.');
        }

        $grouped = AlertMatcher::matchedProductsByCategory($run, $categories);
        if (empty($grouped)) {
            return redirect()->route('tools.pricing-intelligence.alert-settings.index')
                ->with('status', 'No products currently match the checked categories — nothing to send.');
        }

        Notification::route('mail', $validated['test_email'])
            ->notify(new PriceMonitorNearCostAlertNotification($run, $grouped));

        activity('tool.pricing-intelligence')
            ->causedBy($request->user())
            ->withProperties(['test_email' => $validated['test_email']])
            ->log('Price alert test email sent');

        return redirect()->route('tools.pricing-intelligence.alert-settings.index')
            ->with('status', "Test email sent to {$validated['test_email']}.");
    }

    private function scheduledTask(): ScheduledTask
    {
        return ScheduledTask::where('command', self::commandSignature())->firstOrFail();
    }
}
