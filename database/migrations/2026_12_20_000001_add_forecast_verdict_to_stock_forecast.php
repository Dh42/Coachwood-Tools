<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock Forecast's verdict moves onto the forecast engine (decision
 * 2026-12-10, spec 9.4). A row's risk, stock-out date, days of stock and
 * next PO now come from the walk on the live demand model, and the row says
 * so:
 * - basis: 'forecast', or 'average30' where the old 30-day average still
 *   decides (rows written before this, an ASIN the model has no forecast
 *   for, or no recent forecast run).
 * - forecast_run_id, forecast_daily_units: the run and the daily rate used.
 * - unconfirmed_po_units: units on POs Amazon hasn't acknowledged, which the
 *   walk doesn't credit.
 * - avg30_risk_status, avg30_stockout_date: the 30-day average's verdict,
 *   kept beside the new one so the two can still be compared.
 *
 * avg_daily_sales stays the 30-day average.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_forecast', function (Blueprint $table) {
            $table->string('basis', 12)->default('average30');
            $table->unsignedBigInteger('forecast_run_id')->nullable();
            $table->decimal('forecast_daily_units', 10, 3)->nullable();
            $table->unsignedInteger('unconfirmed_po_units')->nullable();
            $table->string('avg30_risk_status', 20)->nullable();
            $table->date('avg30_stockout_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_forecast', function (Blueprint $table) {
            $table->dropColumn(['basis', 'forecast_run_id', 'forecast_daily_units', 'unconfirmed_po_units', 'avg30_risk_status', 'avg30_stockout_date']);
        });
    }
};
