<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Read-only model over v_po_import_lines_latest — the one real Amazon PO
 * line per (po_number, amazon_sku), deduped across however many times that
 * PO was actually uploaded/checked. Any reporting feature (e.g. PO Stats)
 * MUST read through this, never PoImportLine directly, or duplicate
 * uploads get summed and inflate every number — see the view's own
 * migration for the full story on why this matters.
 */
class PoImportLineLatest extends Model
{
    protected $table = 'v_po_import_lines_latest';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'window_start' => 'date',
            'window_end' => 'date',
            'is_caddy' => 'boolean',
        ];
    }
}
