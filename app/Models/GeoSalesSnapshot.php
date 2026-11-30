<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only — never UPDATEd. See the table's own migration for why (Amazon retroactively restates vendor analytics). "Current state" is GeoSalesCurrent, rebuilt by GeoSalesService::refreshCurrentTable(), not read live from here. */
class GeoSalesSnapshot extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'grain', 'source_view', 'schema_version', 'query_hash', 'asin',
        'ship_to_country_code', 'ship_to_province_raw', 'ship_to_province_code',
        'ship_to_city_raw', 'ship_to_city_normalized', 'ship_to_fsa_raw', 'ship_to_fsa_valid',
        'period_start', 'period_end', 'units', 'revenue_amount', 'revenue_currency', 'pulled_at',
    ];

    protected function casts(): array
    {
        return [
            'ship_to_fsa_valid' => 'boolean',
            'period_start' => 'date',
            'period_end' => 'date',
            'pulled_at' => 'datetime',
        ];
    }
}
