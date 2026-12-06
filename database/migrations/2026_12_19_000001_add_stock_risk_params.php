<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 9.4, stock risk: the walk-forward on the forecast engine. Two
 * settings join the versioned forecast parameters:
 * - po_arrival_days: a PO arrives this many days after its ship window ends
 *   (spec 9.4 [C]: the old Stock Forecast's 35, now a parameter).
 * - stock_horizon_days: how far ahead the walk looks (the old tool's 90).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forecast_params', function (Blueprint $table) {
            $table->unsignedSmallInteger('po_arrival_days')->default(35);
            $table->unsignedSmallInteger('stock_horizon_days')->default(90);
        });
    }

    public function down(): void
    {
        Schema::table('forecast_params', function (Blueprint $table) {
            $table->dropColumn(['po_arrival_days', 'stock_horizon_days']);
        });
    }
};
