<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The old app's other product tables (groups, case packs, catalog
 * attributes), empty, on the test `legacy` connection:
 * `legacy:import-products` copies them with the products.
 */
final class LegacyProductGroups
{
    public static function create(): void
    {
        $schema = Schema::connection('legacy');
        foreach (['product_catalog_attributes', 'product_case_pack_history', 'product_group_members', 'product_groups', 'product_group_dimensions'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('product_group_dimensions', function (Blueprint $t) {
            $t->id();
            $t->string('slug');
            $t->string('name');
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->timestamps();
        });
        $schema->create('product_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('dimension_id');
            $t->string('slug');
            $t->string('name');
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->timestamps();
        });
        $schema->create('product_group_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('group_id');
            $t->string('asin');
            $t->string('assigned_by');
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('product_case_pack_history', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->unsignedInteger('case_pack');
            $t->date('effective_from');
            $t->string('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('product_catalog_attributes', function (Blueprint $t) {
            $t->string('asin')->primary();
            $t->string('parent_asin')->nullable();
            $t->boolean('is_parent')->default(false);
            $t->string('brand')->nullable();
            $t->string('product_type')->nullable();
            $t->decimal('servings_per_unit', 8, 2)->nullable();
            $t->string('status')->default('active');
            $t->timestamp('first_seen_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
        });
    }
}
