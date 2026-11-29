<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoHolidayCalendar extends Model
{
    protected $table = 'po_holiday_calendar';

    const UPDATED_AT = null;

    protected $fillable = ['holiday_date', 'description'];

    protected function casts(): array
    {
        return ['holiday_date' => 'date'];
    }
}
