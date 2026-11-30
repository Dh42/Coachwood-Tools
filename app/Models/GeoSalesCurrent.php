<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Materialized "latest pulled_at wins" dedup of GeoSalesSnapshot — read-heavy queries hit this, never the raw snapshots table. Rebuilt via GeoSalesService::refreshCurrentTable(), never written to directly elsewhere. */
class GeoSalesCurrent extends Model
{
    protected $table = 'geo_sales_current';

    public $timestamps = false;

    protected $fillable = [
        'dedup_key', 'grain', 'source_view', 'schema_version', 'query_hash', 'asin',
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
