<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One rule's finding inside an incident, with its evidence (spec 11.2 rule 6). Seen again on a later run, it's updated in place. */
class IncidentSignal extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'detected_at' => 'datetime', 'last_seen_at' => 'datetime', 'cleared_at' => 'datetime', 'evidence_json' => 'array',
            'realized_loss' => 'float', 'weighted_exposure' => 'float', 'gross_at_risk' => 'float',
            'urgency' => 'float', 'quality' => 'float', 'irreversibility' => 'float',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }
}
