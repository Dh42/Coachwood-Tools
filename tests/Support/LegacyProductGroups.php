<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The old app's product group tables, empty, on the test `legacy`
 * connection: `legacy:import-products` copies them with the products
 * (Phase 1, families).
 */
final class LegacyProductGroups
{
    public static function create(): void
    {
        $schema = Schema::connection('legacy');
        foreach (['product_group_members', 'product_groups', 'product_group_dimensions'] as $table) {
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
    }
}
