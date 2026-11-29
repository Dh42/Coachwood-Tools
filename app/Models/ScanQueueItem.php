<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScanQueueItem extends Model
{
    protected $table = 'scan_queue';

    const CREATED_AT = null;

    protected $fillable = ['scan_run_id', 'product_id', 'province_code', 'status', 'attempts'];

    public function scanRun(): BelongsTo
    {
        return $this->belongsTo(ScanRun::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
