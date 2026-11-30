<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GeoProvinceLookup extends Model
{
    protected $table = 'geo_province_lookup';

    public $timestamps = false;

    protected $primaryKey = 'province_name_raw';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['province_name_raw', 'province_code', 'population'];
}
