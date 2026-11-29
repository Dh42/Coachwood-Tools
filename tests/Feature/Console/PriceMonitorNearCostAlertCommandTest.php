<?php

namespace Tests\Feature\Console;

use App\Models\PriceMonitorAlertRecipient;
use App\Models\PriceMonitorAlertSetting;
use App\Models\PriceObservation;
use App\Models\Product;
use App\Models\ScanRun;
use App\Notifications\PriceMonitorNearCostAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\PriceChecks;
use Tests\TestCase;

class PriceMonitorNearCostAlertCommandTest extends TestCase
{
    use PriceChecks, RefreshDatabase;

    // The old app's migration seeded two real recipients; this app's doesn't
    // (the import copies the old app's). Two made-up ones stand in, made in
    // setUp, with the ['nearcost'] category the registration migration seeds.
    // Alphabetical — the command orders recipients by email for a stable, predictable To: line.
    private const DEFAULT_RECIPIENTS = ['alerts-a@example.com', 'alerts-b@example.com'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::DEFAULT_RECIPIENTS as $email) {
            PriceMonitorAlertRecipient::create(['email' => $email]);
        }
    }

    private function completedRun(): ScanRun
    {
        return ScanRun::create([
            'run_date' => today(), 'status' => 'complete', 'total_items' => 4, 'done_items' => 4, 'completed_at' => now(),
        ]);
    }

    private function product(string $asin, float $cost = 10.00): Product
    {
        return Product::create([
            'asin' => $asin, 'sku' => $asin.'-SKU', 'title' => 'Test Product '.$asin, 'type' => 'DRINK_FLAVORED',
            'list_price' => 20.00, 'cost' => $cost, 'active' => true,
        ]);
    }

    private function check(ScanRun $run, Product $product, string $province, ?float $price, string $status = 'ok', ?float $overCostPct = null, bool $blocked = false): PriceObservation
    {
        return $this->priceCheck([
            'scan_run_id' => $run->id, 'product_id' => $product->id, 'province_code' => $province, 'checked_at' => now(),
            'price' => $price, 'seller' => 'Amazon.ca', 'blocked' => $blocked, 'status' => $status, 'over_cost_pct' => $overCostPct,
        ]);
    }

    public function test_emails_matched_products_grouped_by_category_with_asin_sku_cost_and_average_price_only(): void
    {
        Notification::fake();

        $run = $this->completedRun();
        $p = $this->product('B0NEARCOST', cost: 10.00);
        // 5% and 9% over cost — averages to $10.70 across the two priced provinces.
        $this->check($run, $p, 'ON', 10.50, overCostPct: 5.0);
        $this->check($run, $p, 'BC', 10.90, overCostPct: 9.0);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertSentOnDemand(
            PriceMonitorNearCostAlertNotification::class,
            function ($notification, $channels, $notifiable) use ($p) {
                $routes = $notifiable->routes['mail'];
                $row = $notification->grouped['nearcost'][0] ?? null;

                return $routes === self::DEFAULT_RECIPIENTS
                    && $row !== null
                    && array_keys($row) === ['asin', 'sku', 'avg_price', 'cost']
                    && $row['asin'] === 'B0NEARCOST'
                    && $row['sku'] === $p->sku
                    && $row['cost'] === 10.00
                    && abs($row['avg_price'] - 10.70) < 0.001;
            }
        );
    }

    public function test_the_mail_uses_the_wider_price_alert_theme_not_the_app_default(): void
    {
        Notification::fake();

        $run = $this->completedRun();
        $this->check($run, $this->product('B0THEME'), 'ON', 10.50, overCostPct: 5.0);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertSentOnDemand(
            PriceMonitorNearCostAlertNotification::class,
            fn ($notification, $channels, $notifiable) => $notification->toMail($notifiable)->theme === 'price-alert'
        );
    }

    public function test_blocked_cells_are_excluded_from_the_average_price(): void
    {
        Notification::fake();

        $run = $this->completedRun();
        $p = $this->product('B0BLOCKEDCELL');
        $this->check($run, $p, 'ON', 10.50, overCostPct: 5.0);
        $this->check($run, $p, 'BC', null, status: 'blocked', blocked: true);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertSentOnDemand(PriceMonitorNearCostAlertNotification::class, function ($notification) {
            return abs($notification->grouped['nearcost'][0]['avg_price'] - 10.50) < 0.001;
        });
    }

    public function test_below_cost_products_are_not_included_when_only_near_cost_is_configured(): void
    {
        Notification::fake();

        $run = $this->completedRun();
        $p = $this->product('B0BELOWCOST');
        $this->check($run, $p, 'ON', 8.00, status: 'belowcost', overCostPct: -20.0);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_no_email_when_there_is_no_completed_scan_run(): void
    {
        Notification::fake();

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_no_email_when_the_completed_run_has_no_matching_products(): void
    {
        Notification::fake();

        $run = $this->completedRun();
        $p = $this->product('B0FULLYOK');
        $this->check($run, $p, 'ON', 15.00, overCostPct: 50.0);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_uses_the_most_recently_completed_run_not_an_in_progress_one(): void
    {
        Notification::fake();

        $completed = ScanRun::create([
            'run_date' => today()->subDay(), 'status' => 'complete', 'total_items' => 4, 'done_items' => 4, 'completed_at' => now()->subDay(),
        ]);
        $p = $this->product('B0YESTERDAY');
        $this->check($completed, $p, 'ON', 10.50, overCostPct: 5.0);

        // Today's run is still in progress — shouldn't be picked, and shouldn't crash.
        ScanRun::create(['run_date' => today(), 'status' => 'in_progress', 'total_items' => 4, 'done_items' => 2]);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertSentOnDemand(PriceMonitorNearCostAlertNotification::class, function ($notification) use ($completed) {
            return $notification->run->id === $completed->id;
        });
    }

    public function test_no_email_when_no_recipients_are_configured(): void
    {
        Notification::fake();
        PriceMonitorAlertRecipient::query()->delete();

        $run = $this->completedRun();
        $p = $this->product('B0NORECIPIENTS');
        $this->check($run, $p, 'ON', 10.50, overCostPct: 5.0);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_no_email_when_no_categories_are_configured(): void
    {
        Notification::fake();
        PriceMonitorAlertSetting::current()->update(['categories' => []]);

        $run = $this->completedRun();
        $p = $this->product('B0NOCATEGORIES');
        $this->check($run, $p, 'ON', 10.50, overCostPct: 5.0);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_a_product_matching_two_configured_categories_appears_in_both_groups(): void
    {
        Notification::fake();
        PriceMonitorAlertSetting::current()->update(['categories' => ['nearcost', 'discounted']]);

        $run = $this->completedRun();
        // Near cost on ON, 10%+ off list on BC — a real product could hit both at once.
        $p = $this->product('B0TWOGROUPS');
        $this->check($run, $p, 'ON', 10.50, overCostPct: 5.0);
        $this->check($run, $p, 'BC', 9.00, status: 'discounted', overCostPct: -10.0);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertSentOnDemand(PriceMonitorNearCostAlertNotification::class, function ($notification) {
            return isset($notification->grouped['nearcost'], $notification->grouped['discounted'])
                && $notification->grouped['nearcost'][0]['asin'] === 'B0TWOGROUPS'
                && $notification->grouped['discounted'][0]['asin'] === 'B0TWOGROUPS';
        });
    }

    public function test_added_recipient_is_used_and_removed_recipient_is_not(): void
    {
        Notification::fake();
        PriceMonitorAlertRecipient::query()->delete();
        PriceMonitorAlertRecipient::create(['email' => 'onlyme@example.com']);

        $run = $this->completedRun();
        $p = $this->product('B0CUSTOMRECIPIENT');
        $this->check($run, $p, 'ON', 10.50, overCostPct: 5.0);

        $this->artisan('price-monitor:near-cost-alert')->assertSuccessful();

        Notification::assertSentOnDemand(
            PriceMonitorNearCostAlertNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === ['onlyme@example.com']
        );
    }
}
