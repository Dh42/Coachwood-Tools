<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per grain, tracking how far back the historical backfill has reached — a failure partway through resumes from earliest_pulled rather than restarting. */
class GeoBackfillState extends Model
{
    protected $table = 'geo_backfill_state';

    public $timestamps = false;

    protected $primaryKey = 'grain';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['grain', 'earliest_pulled', 'target_start', 'last_run_at', 'last_error'];

    protected function casts(): array
    {
        return [
            'earliest_pulled' => 'date',
            'target_start' => 'date',
            'last_run_at' => 'datetime',
        ];
    }
}
