<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One row per (import, ASIN) — the parsed over-forecast comparison data from an optionally-uploaded internal forecast spreadsheet, computed once at upload time. */
class PoImportForecast extends Model
{
    protected $table = 'po_import_forecast';

    public $timestamps = false;

    protected $fillable = ['import_id', 'asin', 'new_fcst', 'existing_sum', 'notes'];

    public function import(): BelongsTo
    {
        return $this->belongsTo(PoImport::class, 'import_id');
    }
}
