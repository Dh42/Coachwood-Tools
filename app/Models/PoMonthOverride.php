<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoMonthOverride extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['asin', 'month_key', 'override_units', 'reason', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
