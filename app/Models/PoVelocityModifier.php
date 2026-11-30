<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoVelocityModifier extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['asin', 'adjustment_pct', 'effective_from', 'effective_to', 'reason', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'effective_to' => 'date', 'is_active' => 'boolean'];
    }
}
