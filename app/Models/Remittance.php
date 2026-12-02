<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One Amazon payment (spec 7.6), from the Finance Remittance API or an upload of the Vendor Central export. */
class Remittance extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['payment_date' => 'date', 'payment_amount' => 'float', 'line_count' => 'integer', 'lines_fetched_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RemittanceLine::class)->orderBy('line_no');
    }
}
