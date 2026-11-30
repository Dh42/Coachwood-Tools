<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Net PPM watchlist settings that are new here (spec 12.5). Versioned: the latest row by effective_from is current. */
class PpmWatchlistParams extends Model
{
    protected $table = 'ppm_watchlist_params';

    public $timestamps = false;

    protected $fillable = ['effective_from', 'heavy_grams_per_dollar', 'reason', 'changed_by'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'heavy_grams_per_dollar' => 'float',
        ];
    }

    public static function current(): self
    {
        return self::query()->orderByDesc('effective_from')->orderByDesc('id')->first()
            ?? new self(['heavy_grams_per_dollar' => 100]);
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
