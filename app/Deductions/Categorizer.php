<?php

namespace App\Deductions;

use App\Models\DeductionRule;
use Illuminate\Support\Collection;

/**
 * Gives each remittance line a category (spec 12.1). A line Amazon paid
 * (zero or positive) is a payment. A negative line is a deduction: the first
 * active rule, by priority, decides its category and the rate box it counts
 * toward; with no match it's "other", and the page lists those so a rule can
 * be added.
 */
final class Categorizer
{
    /** @var Collection<int, DeductionRule> */
    private Collection $rules;

    public function __construct()
    {
        $this->rules = DeductionRule::where('active', true)->orderBy('priority')->orderBy('id')->get();
    }

    /**
     * @param  array{amount: float, description?: ?string, invoice_type?: ?string, invoice_number?: ?string}  $line
     * @return array{category: string, deduction_rule_id: ?int, nrp_rate_key: ?string}
     */
    public function categorize(array $line): array
    {
        if ($line['amount'] >= 0) {
            return ['category' => Categories::PAYMENT, 'deduction_rule_id' => null, 'nrp_rate_key' => null];
        }
        foreach ($this->rules as $rule) {
            if ($rule->matches($line[$rule->field] ?? null)) {
                return ['category' => $rule->category, 'deduction_rule_id' => $rule->id, 'nrp_rate_key' => $rule->nrp_rate_key];
            }
        }

        return ['category' => 'other', 'deduction_rule_id' => null, 'nrp_rate_key' => null];
    }
}
