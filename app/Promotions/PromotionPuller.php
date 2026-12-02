<?php

namespace App\Promotions;

use App\Amazon\Ingestion\Fetcher;
use App\Amazon\Ingestion\FetchRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Promotion actuals (spec 12.2): Amazon's two vendor performance reports,
 * through the read-only fetcher.
 *
 * - GET_PROMOTION_PERFORMANCE_REPORT (schema promotionReport.json): options
 *   promotionStartDateFrom/To; promotions[] with includedProducts[] per ASIN
 *   (units, revenue, the vendor's funding as amountSpent).
 * - GET_COUPON_PERFORMANCE_REPORT (schema vendorCouponReport.json): options
 *   campaignStartDateFrom/To; campaigns[] with coupons[] and their asins[].
 *   Clips, redemptions and spend are per coupon, not per ASIN.
 *
 * Both take promotions by start date, up to two years back. A promotion read
 * again is updated in place. Each report is a finance_pulls row.
 */
final class PromotionPuller
{
    public const MAX_DAYS_PER_REPORT = 180;

    public function __construct(private readonly Fetcher $fetcher) {}

    /** @return array<string, array{status: string, rows: int, error: ?string}> kind => result */
    public function pull(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->max(CarbonImmutable::now()->subYears(2)->addDay())->startOfDay();

        return [
            'promotions' => $this->pullKind('promotions', 'GET_PROMOTION_PERFORMANCE_REPORT', 'promotionStartDate', $from, $to, fn (array $doc, int $pullId) => $this->savePromotions($doc, $pullId)),
            'coupons' => $this->pullKind('coupons', 'GET_COUPON_PERFORMANCE_REPORT', 'campaignStartDate', $from, $to, fn (array $doc, int $pullId) => $this->saveCoupons($doc, $pullId)),
        ];
    }

    /** @param  callable(array, int): int  $save */
    private function pullKind(string $kind, string $reportType, string $option, CarbonImmutable $from, CarbonImmutable $to, callable $save): array
    {
        $pullId = DB::table('finance_pulls')->insertGetId(['kind' => $kind, 'window_from' => $from->toDateString(), 'window_to' => $to->toDateString(), 'started_at' => now()]);
        $rows = 0;
        $error = null;
        $empty = true;
        try {
            for ($start = $from; $start->lt($to); $start = $start->addDays(self::MAX_DAYS_PER_REPORT)) {
                $end = $start->addDays(self::MAX_DAYS_PER_REPORT)->subSecond()->min($to);
                $result = $this->fetcher->fetch(new FetchRequest('report', ['reportType' => $reportType, 'body' => ['reportOptions' => [
                    $option.'From' => $start->utc()->format('Y-m-d\TH:i:s\Z'), $option.'To' => $end->utc()->format('Y-m-d\TH:i:s\Z'),
                ]]]));
                if ($result->status === 'failed') {
                    $error = $result->errorCode.': '.$result->errorMessage;
                    break;
                }
                if ($result->status !== 'ok' || $result->content === null || trim($result->content) === '') {
                    continue;
                }
                $doc = json_decode($result->content, true);
                if (! is_array($doc)) {
                    $error = 'The report wasn\'t JSON.';
                    break;
                }
                $empty = false;
                $rows += $save($doc, $pullId);
            }
        } catch (Throwable $e) {
            $error = class_basename($e).': '.$e->getMessage();
        }

        $status = $error !== null ? 'failed' : ($empty || $rows === 0 ? 'empty' : 'ok');
        DB::table('finance_pulls')->where('id', $pullId)->update(['status' => $status, 'counts' => json_encode(['rows' => $rows]), 'error' => $error, 'finished_at' => now()]);

        return ['status' => $status, 'rows' => $rows, 'error' => $error];
    }

    private function savePromotions(array $doc, int $pullId): int
    {
        $rows = 0;
        foreach ($doc['promotions'] ?? [] as $p) {
            foreach ($p['includedProducts'] ?? [] as $product) {
                if (empty($product['asin']) || empty($p['promotionId'])) {
                    continue;
                }
                DB::table('promotion_performance')->updateOrInsert(['promotion_id' => mb_substr((string) $p['promotionId'], 0, 64), 'asin' => (string) $product['asin']], [
                    'promotion_name' => isset($p['promotionName']) ? mb_substr((string) $p['promotionName'], 0, 255) : null,
                    'type' => $p['type'] ?? null, 'status' => $p['status'] ?? null, 'creation_channel' => $p['creationChannel'] ?? null,
                    'vendor_code' => $p['vendorCode'] ?? null, 'funding_agreement_id' => $p['fundingAgreementId'] ?? null,
                    'start_at' => self::time($p['startDateTime'] ?? null), 'end_at' => self::time($p['endDateTime'] ?? null),
                    'units_sold' => (int) ($product['productUnitsSold'] ?? 0), 'revenue' => $product['productRevenue'] ?? null,
                    'amount_spent' => $product['productAmountSpent'] ?? null, 'glance_views' => $product['productGlanceViews'] ?? null,
                    'currency' => $product['productRevenueCurrencyCode'] ?? $p['revenueCurrencyCode'] ?? null,
                    'promotion_units_sold' => $p['unitsSold'] ?? null, 'promotion_revenue' => $p['revenue'] ?? null, 'promotion_amount_spent' => $p['amountSpent'] ?? null,
                    'amazon_updated_at' => self::time($p['lastUpdatedDateTime'] ?? null), 'finance_pull_id' => $pullId,
                    'updated_at' => now(),
                ]);
                $rows++;
            }
        }
        DB::table('promotion_performance')->whereNull('created_at')->update(['created_at' => now()]);

        return $rows;
    }

    private function saveCoupons(array $doc, int $pullId): int
    {
        $rows = 0;
        foreach ($doc['campaigns'] ?? [] as $c) {
            foreach ($c['coupons'] ?? [] as $coupon) {
                foreach ($coupon['asins'] ?? [] as $asin) {
                    if (empty($asin['asin']) || empty($coupon['couponId'])) {
                        continue;
                    }
                    DB::table('coupon_performance')->updateOrInsert(['coupon_id' => mb_substr((string) $coupon['couponId'], 0, 64), 'asin' => (string) $asin['asin']], [
                        'campaign_id' => $c['campaignId'] ?? null, 'campaign_name' => isset($c['campaignName']) ? mb_substr((string) $c['campaignName'], 0, 255) : null,
                        'coupon_name' => isset($coupon['name']) ? mb_substr((string) $coupon['name'], 0, 255) : null, 'vendor_code' => $c['vendorCode'] ?? null,
                        'is_subscribe_and_save' => (bool) ($c['isSubscribeAndSave'] ?? false), 'budget_type' => $c['budgetType'] ?? null,
                        'customer_segment' => isset($coupon['customerSegment']) ? mb_substr((string) $coupon['customerSegment'], 0, 60) : null,
                        'once_per_customer' => $coupon['isOncePerCustomer'] ?? null,
                        'start_at' => self::time($coupon['startDateTime'] ?? null), 'end_at' => self::time($coupon['endDateTime'] ?? null),
                        'discount_type' => $asin['discountType'] ?? null, 'discount_amount' => $asin['discountAmount'] ?? null,
                        'clips' => $coupon['clips'] ?? null, 'redemptions' => $coupon['redemptions'] ?? null, 'total_discount' => $coupon['totalDiscount'] ?? null,
                        'budget' => $coupon['budget'] ?? null, 'budget_spent' => $coupon['budgetSpent'] ?? null, 'budget_pct_used' => $coupon['budgetPercentageUsed'] ?? null,
                        'currency' => $c['currencyCode'] ?? null, 'amazon_updated_at' => self::time($c['lastUpdatedDateTime'] ?? null), 'finance_pull_id' => $pullId,
                        'updated_at' => now(),
                    ]);
                    $rows++;
                }
            }
        }
        DB::table('coupon_performance')->whereNull('created_at')->update(['created_at' => now()]);

        return $rows;
    }

    private static function time(?string $value): ?string
    {
        return $value === null || $value === '' ? null : CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s');
    }
}
