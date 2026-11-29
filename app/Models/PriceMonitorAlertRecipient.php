<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceMonitorAlertRecipient extends Model
{
    protected $table = 'price_monitor_alert_recipients';

    protected $fillable = ['email'];
}
