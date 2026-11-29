<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Read-only model over v_po_stats_source. Every query against this MUST
 * filter has_confirmed_acceptance = 1 (or explicitly reason about why not)
 * — see the view's own migration for why an unfiltered query
 * misrepresents brand-new API-only-observed POs as total losses.
 */
class PoStatsSource extends Model
{
    protected $table = 'v_po_stats_source';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'window_start' => 'date',
            'window_end' => 'date',
            'has_confirmed_acceptance' => 'boolean',
        ];
    }
}
