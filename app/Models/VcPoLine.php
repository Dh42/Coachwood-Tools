<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only — never UPDATEd. See the table's own migration for the
 * source='seed_csv' vs 'api' provenance story and why the fulfillment
 * columns are hardcoded 0 (not real zeroes) on api-sourced rows.
 */
class VcPoLine extends Model
{
    protected $table = 'amazon_po_lines';

    const UPDATED_AT = null;

    protected $fillable = [
        'source', 'po_number', 'asin', 'sku', 'product_name', 'status', 'order_date', 'window_start',
        'window_end', 'ship_to_location', 'requested_quantity', 'accepted_quantity', 'asn_quantity',
        'received_quantity', 'cancelled_quantity', 'remaining_quantity', 'cost', 'currency',
        'expected_date', 'cancellation_deadline', 'pulled_at',
    ];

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
