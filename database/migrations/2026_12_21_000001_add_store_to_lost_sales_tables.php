<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lost Sales for more than one Shopify store (decision D7: "a version for
 * the other brand will follow"). Every row says which store it is for;
 * every existing row is BioSteel's (`BS`).
 *
 * inventory_snapshots is large (about 333,000 rows a day, 90 days kept), so
 * it gets the column and no new index: a column with a default is added
 * without rewriting the table (MariaDB 10.3 and later), and nothing reads
 * the table by store. The daily history tables are unique per store.
 */
return new class extends Migration
{
    private const TABLES = [
        'inventory_snapshots', 'inventory_item_variants', 'inventory_history_daily',
        'sales_history_daily', 'variant_availability_intervals', 'lost_sales_estimates',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('store', 8)->default('BS');
            });
        }

        foreach (['inventory_history_daily', 'sales_history_daily'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['product_title', 'day']);
                $table->unique(['store', 'product_title', 'day']);
            });
        }

        Schema::table('variant_availability_intervals', function (Blueprint $table) {
            $table->index(['store', 'started_at']);
        });
        Schema::table('lost_sales_estimates', function (Blueprint $table) {
            $table->index(['store', 'computed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('lost_sales_estimates', function (Blueprint $table) {
            $table->dropIndex(['store', 'computed_at']);
        });
        Schema::table('variant_availability_intervals', function (Blueprint $table) {
            $table->dropIndex(['store', 'started_at']);
        });

        foreach (['inventory_history_daily', 'sales_history_daily'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['store', 'product_title', 'day']);
                $table->unique(['product_title', 'day']);
            });
        }

        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('store');
            });
        }
    }
};
