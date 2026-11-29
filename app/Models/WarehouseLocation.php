<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class WarehouseLocation extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'code', 'is_bulk', 'company', 'first_name', 'last_name',
        'address1', 'address2', 'city', 'province', 'postal_code', 'country',
    ];

    protected function casts(): array
    {
        return ['is_bulk' => 'boolean'];
    }

    public function scopeBulk(Builder $query, bool $bulk): Builder
    {
        return $query->where('is_bulk', $bulk);
    }

    /**
     * Ported from the legacy resolveShipTo() — a substring match against
     * the raw Amazon "Ship-to location" field (which embeds the warehouse
     * code inside a longer descriptive string), not an exact match.
     */
    public static function resolveShipTo(string $shipTo, bool $bulk = false): ?self
    {
        $upper = strtoupper($shipTo);

        return static::query()->bulk($bulk)->get()
            ->first(fn (self $location) => str_contains($upper, $location->code));
    }
}
