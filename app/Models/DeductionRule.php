<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How a remittance line is categorised: the first active rule, by priority, whose pattern its field matches. */
class DeductionRule extends Model
{
    public const FIELDS = ['description' => 'Description', 'invoice_type' => 'Invoice type', 'invoice_number' => 'Invoice number'];

    public const MATCHES = ['contains' => 'contains', 'starts_with' => 'starts with'];

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'priority' => 'integer'];
    }

    public function matches(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        return $this->match === 'starts_with'
            ? str_starts_with(mb_strtolower($value), mb_strtolower($this->pattern))
            : str_contains(mb_strtolower($value), mb_strtolower($this->pattern));
    }
}
