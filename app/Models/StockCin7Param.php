<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockCin7Param extends Model
{
    protected $table = 'stock_cin7_params';

    public $timestamps = false;

    protected $fillable = ['min_days_to_expiry', 'effective_from', 'reason', 'changed_by'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
        ];
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /** The current threshold — latest row, matching cin7GetCurrentExpiryParams()'s "latest (only) row" semantics. */
    public static function current(): ?self
    {
        return static::orderByDesc('effective_from')->orderByDesc('id')->first();
    }
}
