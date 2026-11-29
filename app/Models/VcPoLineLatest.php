<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read-only model over amazon_po_lines_latest — one row per (po_number, asin), "current state" of that line. See the view's own migration for why product_name is COALESCEd. */
class VcPoLineLatest extends Model
{
    protected $table = 'amazon_po_lines_latest';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'window_start' => 'date',
            'window_end' => 'date',
            'expected_date' => 'date',
            'cancellation_deadline' => 'date',
            'pulled_at' => 'datetime',
        ];
    }
}
