<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PoImport extends Model
{
    protected $fillable = [
        'uploaded_by', 'imported_at', 'original_filename', 'is_bulk', 'forecast_date', 'xls_blob',
        'forecast_filename', 'forecast_xls_blob',
    ];

    protected function casts(): array
    {
        return [
            'imported_at' => 'datetime',
            'is_bulk' => 'boolean',
            'forecast_date' => 'date',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PoImportLine::class, 'import_id');
    }
}
