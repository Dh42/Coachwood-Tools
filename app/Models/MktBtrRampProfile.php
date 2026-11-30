<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Normalized (% of steady-state) week-by-week shape derived from one real Born to Run launch's PO order-quantity progression — see MarketplaceForecastService::deriveBtrRampProfiles(). */
class MktBtrRampProfile extends Model
{
    public $timestamps = false;

    protected $fillable = ['source_asin', 'label', 'week_number', 'units_pct_of_steady_state'];
}
