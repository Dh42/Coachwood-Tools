<?php

namespace App\Models;

use App\Deductions\Categories;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an Amazon payment: an invoice paid, or a deduction. The amount
 * is Amazon's, signed (a deduction is negative); deductionAmount() is the
 * money Amazon kept, positive.
 */
class RemittanceLine extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date', 'dispute_updated_at' => 'datetime', 'line_no' => 'integer',
            'amount' => 'float', 'tax_amount' => 'float', 'withholding_amount' => 'float', 'terms_discount' => 'float', 'amount_paid' => 'float',
        ];
    }

    public function remittance(): BelongsTo
    {
        return $this->belongsTo(Remittance::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(DeductionRule::class, 'deduction_rule_id');
    }

    public function disputeUpdater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispute_updated_by');
    }

    public function isDeduction(): bool
    {
        return $this->category !== Categories::PAYMENT;
    }

    public function deductionAmount(): float
    {
        return $this->isDeduction() ? abs($this->amount) : 0.0;
    }
}
