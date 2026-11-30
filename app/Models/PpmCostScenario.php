<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PpmCostScenario extends Model
{
    protected $table = 'ppm_cost_scenarios';

    public $timestamps = false;

    protected $fillable = ['asin', 'proposed_new_cost', 'effective_from', 'is_active', 'reason', 'changed_by'];

    protected function casts(): array
    {
        return [
            'proposed_new_cost' => 'float',
            'effective_from' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}
