<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PoImportLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'import_id', 'line_index', 'po_number', 'amazon_sku', 'cin7_sku', 'asin', 'product_name',
        'ship_to_location', 'window_start', 'window_end', 'requested_qty', 'accepted_qty', 'cost', 'is_caddy',
    ];

    protected function casts(): array
    {
        return [
            'window_start' => 'date',
            'window_end' => 'date',
            'is_caddy' => 'boolean',
        ];
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(PoImport::class, 'import_id');
    }
}
