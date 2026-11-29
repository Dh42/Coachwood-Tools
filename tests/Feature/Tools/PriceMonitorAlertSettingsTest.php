<?php

namespace Tests\Feature\Tools;

use App\Console\Commands\PriceMonitorNearCostAlertCommand;
use App\Models\PriceMonitorAlertRecipient;
use App\Models\PriceMonitorAlertSetting;
use App\Models\Product;
use App\Models\ScanRun;
use App\Models\ScheduledTask;
use App\Models\Tool;
use App\Models\User;
use App\Notifications\PriceMonitorNearCostAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\Support\PriceChecks;
use Tests\TestCase;

class PriceMonitorAlertSettingsTest extends TestCase
{
    use PriceChecks, RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);

        $this->tool = Tool::where('slug', 'pricing-intelligence')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.pricing-intelligence.alert-settings.index'))->assertForbidden();
    }

    /** Changed: the old app's migration seeded two real recipients; this app's doesn't (the import copies them). */
    public function test_shows_the_recipients_and_categories(): void
    {
        PriceMonitorAlertRecipient::create(['email' => 'alerts-a@example.com']);
        PriceMonitorAlertRecipient::create(['email' => 'alerts-b@example.com']);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.pricing-intelligence.alert-settings.index'));

        $response->assertOk();
        $response->assertSee('alerts-a@example.com');
        $response->assertSee('alerts-b@example.com');
        $response->assertSee('Near cost (any)');
    }

    public function test_a_recipient_can_be_added(): void
    {
        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.pricing-intelligence.alert-settings.recipients.store'), ['email' => 'new.person@example.com']);

        $response->assertRedirect();
        $this->assertDatabaseHas('price_monitor_alert_recipients', ['email' => 'new.person@example.com']);
    }

    public function test_adding_a_duplicate_recipient_fails_validation_case_insensitively(): void
    {
        PriceMonitorAlertRecipient::create(['email' => 'dup@example.com']);

        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.pricing-intelligence.alert-settings.recipients.store'), ['email' => 'DUP@example.com']);

        $response->assertSessionHasErrors('email');
        $this->assertSame(1, PriceMonitorAlertRecipient::where('email', 'dup@example.com')->count());
    }

    public function test_a_recipient_can_be_removed(): void
    {
        $recipient = PriceMonitorAlertRecipient::create(['email' => 'gone@example.com']);

        $response = $this->actingAs($this->userWithAccess())
            ->delete(route('tools.pricing-intelligence.alert-settings.recipients.destroy', $recipient));

        $response->assertRedirect();
        $this->assertDatabaseMissing('price_monitor_alert_recipients', ['email' => 'gone@example.com']);
    }

    public function test_categories_can_be_updated(): void
    {
        $response = $this->actingAs($this->userWithAccess())
            ->put(route('tools.pricing-intelligence.alert-settings.categories.update'), [
                'categories' => ['belowcost', 'gap'],
            ]);

        $response->assertRedirect();
        $this->assertSame(['belowcost', 'gap'], PriceMonitorAlertSetting::current()->categories);
    }

    public function test_unchecking_every_category_clears_the_list_rather_than_leaving_it_unchanged(): void
    {
        $response = $this->actingAs($this->userWithAccess())
            ->put(route('tools.pricing-intelligence.alert-settings.categories.update'), []);

        $response->assertRedirect();
        $this->assertSame([], PriceMonitorAlertSetting::current()->categories);
    }

    public function test_an_invalid_category_key_is_rejected(): void
    {
        $response = $this->actingAs($this->userWithAccess())
            ->put(route('tools.pricing-intelligence.alert-settings.categories.update'), [
                'categories' => ['not-a-real-category'],
            ]);

        $response->assertSessionHasErrors('categories.0');
        $this->assertSame(['nearcost'], PriceMonitorAlertSetting::current()->categories);
    }

    private function scheduledTask(): ScheduledTask
    {
        return ScheduledTask::where('command', (new PriceMonitorNearCostAlertCommand)->getName())->firstOrFail();
    }

    public function test_shows_the_current_send_time_and_timezone(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.pricing-intelligence.alert-settings.index'));

        $response->assertOk();
        $response->assertSee('07:00', false);
        $response->assertSee('America/Toronto');
    }

    public function test_send_time_can_be_updated(): void
    {
        $response = $this->actingAs($this->userWithAccess())
            ->put(route('tools.pricing-intelligence.alert-settings.schedule.update'), [
                'send_time' => '15:30',
                'timezone' => 'America/Vancouver',
            ]);

        $response->assertRedirect();
        $task = $this->scheduledTask();
        $this->assertSame('30 15 * * *', $task->cron_expression);
        $this->assertSame('America/Vancouver', $task->timezone);
    }

    public function test_an_invalid_send_time_is_rejected(): void
    {
        $before = $this->scheduledTask()->cron_expression;

        $response = $this->actingAs($this->userWithAccess())
            ->put(route('tools.pricing-intelligence.alert-settings.schedule.update'), [
                'send_time' => 'not-a-time',
                'timezone' => 'America/Toronto',
            ]);

        $response->assertSessionHasErrors('send_time');
        $this->assertSame($before, $this->scheduledTask()->fresh()->cron_expression);
    }

    public function test_an_invalid_timezone_is_rejected(): void
    {
        $response = $this->actingAs($this->userWithAccess())
            ->put(route('tools.pricing-intelligence.alert-settings.schedule.update'), [
                'send_time' => '08:00',
                'timezone' => 'Not/A_Real_Zone',
            ]);

        $response->assertSessionHasErrors('timezone');
    }

    public function test_send_test_emails_the_given_address_with_current_matches_and_leaves_recipients_untouched(): void
    {
        Notification::fake();

        $run = ScanRun::create(['run_date' => today(), 'status' => 'complete', 'total_items' => 1, 'done_items' => 1, 'completed_at' => now()]);
        $product = Product::create(['asin' => 'B0TESTSEND', 'sku' => 'B0TESTSEND-SKU', 'title' => 'Test Send Product', 'type' => 'DRINK_FLAVORED', 'list_price' => 20, 'cost' => 10, 'active' => true]);
        $this->priceCheck([
            'scan_run_id' => $run->id, 'product_id' => $product->id, 'province_code' => 'ON', 'checked_at' => now(),
            'price' => 10.50, 'seller' => 'Amazon.ca', 'blocked' => false, 'status' => 'ok', 'over_cost_pct' => 5.0,
        ]);

        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.pricing-intelligence.alert-settings.test-send'), ['test_email' => 'tester@example.com']);

        $response->assertRedirect();
        Notification::assertSentOnDemand(
            PriceMonitorNearCostAlertNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'tester@example.com'
                && $notification->grouped['nearcost'][0]['asin'] === 'B0TESTSEND'
        );
        Notification::assertSentOnDemandTimes(PriceMonitorNearCostAlertNotification::class, 1);
    }

    public function test_send_test_with_no_completed_run_sends_nothing(): void
    {
        Notification::fake();

        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.pricing-intelligence.alert-settings.test-send'), ['test_email' => 'tester@example.com']);

        $response->assertRedirect();
        Notification::assertNothingSent();
    }

    public function test_send_test_with_an_invalid_email_is_rejected(): void
    {
        Notification::fake();

        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.pricing-intelligence.alert-settings.test-send'), ['test_email' => 'not-an-email']);

        $response->assertSessionHasErrors('test_email');
        Notification::assertNothingSent();
    }
}
