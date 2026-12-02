<?php

namespace App\Services\ControlCentre;

use App\Models\ControlCentreAiSummary;
use App\Services\Anthropic\AnthropicClient;
use Illuminate\Support\Facades\Log;

/**
 * The nightly AI summary on each Control Centre product card (spec 11.5,
 * decision 2026-12-01: kept as it is), ported from the old app's
 * VcBirdseyeAiSummaryService unchanged apart from its table. Its input is
 * ProductCards::allWithFlags(), the same data the page shows. One row per
 * ASIN in control_centre_ai_summaries, overwritten in place.
 *
 * content_hash skips a real LLM call for any ASIN whose underlying card
 * data hasn't changed since the last run — meaningful savings on a daily
 * job where most cards' numbers move only a little day to day.
 */
class AiSummaryService
{
    private const MAX_TOKENS = 400;

    /** Set by generateOne() when it returns 'failed' — surfaced in the command's output (and so the failure email). */
    private ?string $lastFailureReason = null;

    private const SYSTEM_PROMPT = <<<'PROMPT'
        You are writing a short internal status summary of a single Amazon
        product for a busy operations dashboard. You will be given its
        stock/pricing, revenue, Amazon engagement metrics, listing quality
        (including a CDQ content-quality grade), Subscribe & Save data,
        regional sales, customer sentiment, and both an internal and
        Amazon's own sales forecast.

        Write a plain-text summary of AT MOST 5 sentences — no markdown, no
        bullet points, no headers, just a short flowing paragraph. Ground
        every claim strictly in the data given; never invent a number or
        fact that isn't present. Lead with whatever is most notable or
        actionable (a real risk — low stock, negative margin, poor CDQ
        grade, negative sentiment — or genuinely strong performance), not
        a rote recitation of every field. If a section has no data, simply
        don't mention it rather than noting its absence.
        PROMPT;

    public function __construct(private readonly ?string $model = null) {}

    /**
     * @param  array<int, array<string, mixed>>  $cards  from ProductCards::allWithFlags()
     * @return array{generated: int, skipped: int, failed: array<int, string>, failure_reasons: array<string, string>}
     */
    public function generateForCards(array $cards): array
    {
        $generated = 0;
        $skipped = 0;
        $failed = [];
        $failureReasons = [];

        foreach ($cards as $card) {
            $this->lastFailureReason = null;
            $outcome = $this->generateOne($card);
            match ($outcome) {
                'generated' => $generated++,
                'skipped' => $skipped++,
                default => $failed[] = $card['product']->asin,
            };
            if ($outcome === 'failed') {
                $failureReasons[$card['product']->asin] = $this->lastFailureReason ?? 'unknown';
            }
        }

        return ['generated' => $generated, 'skipped' => $skipped, 'failed' => $failed, 'failure_reasons' => $failureReasons];
    }

    private function generateOne(array $card): string
    {
        $asin = $card['product']->asin;
        $input = $this->buildSummaryInput($card);
        $encoded = json_encode($input);
        if ($encoded === false) {
            // e.g. an INF/NAN from a zero-base ratio, or invalid UTF-8 in a
            // snippet — sending "" would just get a 400 back with no clue why.
            $this->lastFailureReason = 'card data not JSON-encodable: '.json_last_error_msg();
            Log::warning('Control Centre AI summary: '.$this->lastFailureReason, ['asin' => $asin]);

            return 'failed';
        }
        $contentHash = hash('sha256', $encoded);

        $existing = ControlCentreAiSummary::where('asin', $asin)->first();
        if ($existing !== null && $existing->content_hash === $contentHash) {
            return 'skipped';
        }

        $client = new AnthropicClient($this->model);
        $response = $client->sendMessage(self::SYSTEM_PROMPT, $encoded, self::MAX_TOKENS);
        if ($response === null) {
            $this->lastFailureReason = $client->lastError ?? 'Anthropic call failed';
            Log::warning('Control Centre AI summary: Anthropic call failed, keeping previous summary', ['asin' => $asin, 'reason' => $this->lastFailureReason]);

            return 'failed';
        }

        $text = AnthropicClient::extractText($response);
        if (empty(trim((string) $text))) {
            $this->lastFailureReason = 'empty/malformed response (stop_reason: '.($response['stop_reason'] ?? 'none').')';
            Log::warning('Control Centre AI summary: empty/malformed response, keeping previous summary', ['asin' => $asin]);

            return 'failed';
        }

        ControlCentreAiSummary::updateOrCreate(
            ['asin' => $asin],
            [
                'content_hash' => $contentHash,
                'summary' => trim($text),
                'model' => $this->model ?? config('services.anthropic.model'),
                'generated_at' => now(),
            ]
        );

        return 'generated';
    }

    /**
     * Plain-array extraction of exactly what the card shows — the
     * summary's whole point is to describe what's already on screen, not
     * to introduce a second, differently-scoped view of the product.
     */
    private function buildSummaryInput(array $card): array
    {
        $p = $card['product'];
        $sr = $card['stock_risk'];
        $rp = $card['realized_price'];
        $traffic = $card['traffic'];
        $la = $card['listing_audit'];
        $rep = $card['replenishment'];
        $cdq = $card['cdq'];
        $sent = $card['sentiment'];

        return [
            'title' => $p->title,
            'asin' => $p->asin,
            'flags' => $card['flags'] ?? [],
            'stock' => [
                'on_hand' => $sr?->current_inventory_units,
                'days_of_stock' => $sr?->simple_days_of_stock,
                'risk_status' => $sr?->risk_status,
                'open_po_units' => $card['open_po_units'],
            ],
            'revenue' => [
                'last_30d_revenue' => $card['revenue_30d'],
                'net_realized_per_unit' => $rp['net_per_unit'] ?? null,
                'cogs' => $p->cogs,
                'residual_13wk' => $rp['residual'] ?? null,
                'revenue_13wk_change_pct' => $rp['revenue_change_pct'] ?? null,
            ],
            'amazon_engagement_30d' => [
                'glance_views' => $traffic['glance_views'] ?? null,
                'lost_buy_box_pct' => $traffic['avg_lost_featured_offer_pct'] ?? null,
                'sell_through_pct' => $traffic['avg_sell_through_rate_pct'] ?? null,
            ],
            'listing_quality' => $la ? [
                'aplus_status' => $la->aplus_status,
                'image_count' => $la->image_count,
                'bullet_point_count' => $la->bullet_point_count,
            ] : null,
            'cdq_score' => $cdq ? ['grade' => $cdq['grade'], 'total_score' => $cdq['total_score']] : null,
            'subscribe_and_save' => $rep ? [
                'active_subscriptions' => $rep['active_subscriptions'],
                'revenue_penetration_pct' => $rep['revenue_penetration_pct'],
                'lost_to_oos_30d' => $rep['lost_revenue_due_to_oos_30d'],
            ] : null,
            'top_provinces' => collect($card['province_sales'] ?? [])->take(5)->map(fn ($ps) => [
                'province' => $ps['province_code'], 'units' => $ps['units'], 'change_pct' => $ps['change_pct'],
            ])->values()->all(),
            'sentiment' => $sent ? [
                'top_positive' => $sent['top_positive_topic']['topic'] ?? null,
                'top_negative' => $sent['top_negative_topic']['topic'] ?? null,
            ] : null,
            'po_forecast_next_3mo' => $card['forecasts']['po_forecast']['monthly'] ?? [],
            'marketplace_forecast_next_3mo' => $card['forecasts']['marketplace_forecast']['monthly'] ?? [],
        ];
    }
}
