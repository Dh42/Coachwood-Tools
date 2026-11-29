<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog and product identity (build spec 7.3; Phase 1 plan, default 1).
 *
 * - catalog_asins: every ASIN any source has returned, with or without a
 *   product row. `products` stays a copy of the old app's until Phase 3, so
 *   ASINs it lacks are kept here instead of being added to it.
 * - product_unit_specs: what one unit of a product is, keyed by ASIN.
 * - product_group_dimensions, product_groups, product_group_members: copies
 *   of the old app's (spec 7.3: reuse them for families), synced with the
 *   products copy. The family is the "product-line" dimension.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_asins', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20)->unique();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            // active, inactive (in products, switched off), untracked (not in products)
            $table->string('lifecycle_status', 20);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            // source => last date it returned the ASIN: sales, inventory, forecast, purchase_orders, price_monitor, products
            $table->json('sources_json')->nullable();
            $table->timestamps();
        });

        Schema::create('product_unit_specs', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('family_id')->nullable();
            // tub, stick pack, RTD, bar, other
            $table->string('form', 30)->nullable();
            $table->string('flavour', 80)->nullable();
            $table->string('gtin', 20)->nullable();
            // serving, ml, gram
            $table->string('unit_basis', 10)->nullable();
            $table->unsignedInteger('units_per_pack')->nullable();
            $table->decimal('total_servings', 10, 2)->nullable();
            $table->decimal('total_volume_ml', 10, 2)->nullable();
            $table->decimal('net_weight_g', 10, 2)->nullable();
            $table->decimal('ship_weight_g', 10, 2)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['asin', 'valid_to']);
        });

        Schema::create('product_group_dimensions', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 32)->unique();
            $table->string('name', 64);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dimension_id');
            $table->string('slug', 64);
            $table->string('name', 128);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['dimension_id', 'slug']);
        });

        Schema::create('product_group_members', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_id');
            $table->string('asin', 10);
            $table->string('assigned_by', 10);
            $table->timestamp('created_at')->nullable();

            $table->unique(['group_id', 'asin']);
            $table->index('asin');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_group_members');
        Schema::dropIfExists('product_groups');
        Schema::dropIfExists('product_group_dimensions');
        Schema::dropIfExists('product_unit_specs');
        Schema::dropIfExists('catalog_asins');
    }
};
