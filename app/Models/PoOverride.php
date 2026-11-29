<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only audit log — a NULL override_type row is an explicit "reverted to computed" state, kept in history. */
class PoOverride extends Model
{
    public $timestamps = false;

    protected $fillable = ['po_number', 'override_type', 'reason', 'changed_by', 'changed_at'];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
