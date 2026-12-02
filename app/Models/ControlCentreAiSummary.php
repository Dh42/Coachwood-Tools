<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The nightly AI summary on a Control Centre product card (the old vc_birdseye_ai_summary). One row per ASIN, overwritten. */
class ControlCentreAiSummary extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['generated_at' => 'datetime'];
    }
}
