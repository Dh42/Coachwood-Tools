<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A detection pass upserts by (asin, detection_signal) and never touches a row already confirmed/dismissed — enforced in MarketplaceForecastService::detectEolCandidates(), not by the schema alone. */
class MktEolCandidate extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'asin', 'detection_signal', 'detail', 'detected_at', 'status',
        'reviewed_by', 'reviewed_at', 'successor_asin', 'end_date',
    ];

    protected function casts(): array
    {
        return [
            'detected_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'end_date' => 'date',
        ];
    }

    public function reviewedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
