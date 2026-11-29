<?php

use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Products (decision 2026-11-29: product editing moves here from the old
 * Price Monitor's products page). Read-only until the `products` cutover
 * group moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'products',
            'name' => 'Products',
            'description' => 'The Vendor Central (Amazon.ca) product list every Amazon tool reads: add, edit or retire products, set COGS and case packs, and import a Vendor Central export.',
            'group' => 'Amazon · Data',
            'icon' => 'box',
            'url' => '/tools/products',
        ]);
    }

    public function down(): void
    {
        ToolRegistry::unregister('products');
    }
};
