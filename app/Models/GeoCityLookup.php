<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Auto-registered by GeoSalesService::normalizeCity() the first time an unseen (province, raw city) pair is ingested — never silently dropped. city_normalized is editable later; city_raw is retained as the join key. */
class GeoCityLookup extends Model
{
    protected $table = 'geo_city_lookup';

    public $timestamps = false;

    protected $fillable = ['province_code', 'city_raw', 'city_normalized'];
}
