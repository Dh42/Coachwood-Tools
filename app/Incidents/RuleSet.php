<?php

namespace App\Incidents;

use App\Incidents\Rules\DataReliabilityRule;
use App\Incidents\Rules\DeductionAnomalyRule;
use App\Incidents\Rules\ForecastDivergenceRule;
use App\Incidents\Rules\LowMarginRule;
use App\Incidents\Rules\OtherSellerRule;
use App\Incidents\Rules\PoShortfallRule;
use App\Incidents\Rules\PoSurgeRule;
use App\Incidents\Rules\PriceEventRule;
use App\Incidents\Rules\Rule;
use App\Incidents\Rules\StockOutRule;

/**
 * The first-release rules (spec 11.1), in the spec's order. Costco value
 * shortfall isn't one: the value guard isn't wanted (decision D3). The
 * tenth, deduction anomaly, came with the Deductions Tracker (batch 2).
 */
final class RuleSet
{
    public const CLASSES = [
        PriceEventRule::class,
        OtherSellerRule::class,
        LowMarginRule::class,
        StockOutRule::class,
        PoSurgeRule::class,
        PoShortfallRule::class,
        ForecastDivergenceRule::class,
        DataReliabilityRule::class,
        DeductionAnomalyRule::class,
    ];

    /** @return array<string, Rule> key => rule */
    public static function all(): array
    {
        $rules = [];
        foreach (self::CLASSES as $class) {
            $rule = app($class);
            $rules[$rule->key()] = $rule;
        }

        return $rules;
    }

    /** @return array<string, string> key => label */
    public static function labels(): array
    {
        return array_map(fn (Rule $r) => $r->label(), self::all());
    }
}
