<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Amazon.ca scan. Ported from the old app, plus `source` (old_app for
 * the copied runs) and `tier` (spec 10.3; null for the old daily runs).
 */
class ScanRun extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'run_date', 'status', 'source', 'tier', 'total_items', 'done_items', 'consecutive_blocks',
        'note', 'started_at', 'completed_at', 'last_ran_at',
    ];

    protected function casts(): array
    {
        return [
            'run_date' => 'date:Y-m-d',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_ran_at' => 'datetime',
        ];
    }

    public function queueItems(): HasMany
    {
        return $this->hasMany(ScanQueueItem::class);
    }

    public function observations(): HasMany
    {
        return $this->hasMany(PriceObservation::class);
    }
}
