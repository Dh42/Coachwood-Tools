<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoBulkBuyScenario extends Model
{
    protected $table = 'po_bulk_buy_scenarios';

    const UPDATED_AT = null;

    protected $fillable = ['asin', 'expected_date', 'expected_units', 'discount_pct', 'note', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['expected_date' => 'date', 'is_active' => 'boolean'];
    }
}
