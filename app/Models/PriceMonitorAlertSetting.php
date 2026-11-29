<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceMonitorAlertSetting extends Model
{
    protected $table = 'price_monitor_alert_settings';

    protected $fillable = ['categories'];

    protected function casts(): array
    {
        return [
            'categories' => 'array',
        ];
    }

    /** Single-row-in-practice settings, edited in place — always the earliest (seeded) row. */
    public static function current(): self
    {
        return static::query()->orderBy('id')->first() ?? new self(['categories' => []]);
    }
}
