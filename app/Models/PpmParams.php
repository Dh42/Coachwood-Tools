<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PpmParams extends Model
{
    protected $table = 'ppm_params';

    public $timestamps = false;

    protected $fillable = [
        'effective_from', 'owner', 'ppm_warning_threshold_pct', 'ppm_critical_threshold_pct',
        'unsupported_ppm_critical', 'decline_rate_threshold_pct', 'min_shipped_units_window',
        'reason', 'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'unsupported_ppm_critical' => 'boolean',
        ];
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
