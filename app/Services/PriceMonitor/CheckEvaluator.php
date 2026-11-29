<?php

namespace App\Services\PriceMonitor;

/**
 * Same red/orange/gap evaluation the legacy dashboard always did, producing
 * a row shaped for the price_checks table.
 */
final class CheckEvaluator
{
    /**
     * @param  array{list_price: ?float, cost: ?float}  $product
     * @param  ?array{price: ?float, pageList: ?float, source: ?string, blocked: bool, deliveryText: ?string}  $live
     */
    public static function evaluate(array $product, ?array $live, float $discountThreshold): array
    {
        $price = $live['price'] ?? null;
        $list = $product['list_price'];
        $cost = $product['cost'];

        $discount = ($price !== null && $list !== null && $list > 0)
            ? ($list - $price) / $list
            : null;

        $overCost = ($price !== null && $cost !== null && $cost > 0)
            ? ($price - $cost) / $cost
            : null;

        $status = match (true) {
            $live['blocked'] ?? false => 'blocked',
            $price === null => 'nooffer',
            $cost !== null && $price < $cost => 'belowcost',
            $discount !== null && $discount >= $discountThreshold => 'discounted',
            $list === null && $cost === null => 'nodata',
            default => 'ok',
        };

        $deliveryText = $live['deliveryText'] ?? null;

        return [
            'price' => $price,
            'page_list_price' => $live['pageList'] ?? null,
            'seller' => $live['source'] ?? null,
            'blocked' => (bool) ($live['blocked'] ?? false),
            'delivery_text' => $deliveryText,
            'delivery_days' => DeliveryDateParser::parse($deliveryText),
            'discount_pct' => $discount === null ? null : round($discount * 100, 1),
            'over_cost_pct' => $overCost === null ? null : round($overCost * 100, 1),
            'status' => $status,
        ];
    }
}
