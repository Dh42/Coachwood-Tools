<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProvinceCookie extends Model
{
    protected $primaryKey = 'province_code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['province_code', 'cookie_header', 'fetched_at'];

    protected function casts(): array
    {
        return [
            'fetched_at' => 'datetime',
        ];
    }
}
