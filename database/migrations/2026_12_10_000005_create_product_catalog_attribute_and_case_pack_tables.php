<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The old app's two other product tables, unchanged (decision 2026-11-29:
 * product editing moves here). Copied by legacy:import-products until the
 * `products` group moves:
 * - product_catalog_attributes: parent ASIN, brand, product type, servings,
 *   first and last seen, from the Vendor Central catalog import
 * - product_case_pack_history: case pack per ASIN, by effective date
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_catalog_attributes', function (Blueprint $table) {
            $table->string('asin', 10)->primary();
            $table->foreign('asin')->references('asin')->on('products')->cascadeOnDelete();
            $table->string('parent_asin', 10)->nullable()->index();
            $table->boolean('is_parent')->default(false);
            $table->string('brand', 64)->nullable();
            $table->string('product_type', 64)->nullable();
            $table->decimal('servings_per_unit', 8, 2)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index('is_parent');
        });

        Schema::create('product_case_pack_history', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->unsignedInteger('case_pack');
            $table->date('effective_from');
            $table->string('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['asin', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_case_pack_history');
        Schema::dropIfExists('product_catalog_attributes');
    }
};
