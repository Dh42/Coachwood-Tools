<?php

namespace App\Legacy;

use Illuminate\Support\Facades\DB;

/**
 * `compare:products`: every row of the product tables this app takes over
 * when the `products` group moves (decision 2026-11-29), hashed on both
 * sides. Counts and hashes only.
 */
final class ProductsComparison
{
    /** @return list<array{section: string, old_rows: int, new_rows: int, old_hash: string, new_hash: string, match: bool}> */
    public function run(): array
    {
        $sections = [];
        foreach (MirrorImports::PRODUCT_OWNED as $table) {
            $sections[$table] = fn (?string $c) => DB::connection($c)->table($table)->orderBy('id')->get(MirrorImports::PRODUCTS[$table]);
        }
        $sections['product_catalog_attributes'] = fn (?string $c) => DB::connection($c)->table('product_catalog_attributes')->orderBy('asin')->get(MirrorImports::CATALOG_ATTRIBUTES);

        $out = [];
        foreach ($sections as $name => $rows) {
            $old = $rows('legacy')->map(fn ($r) => RowHasher::normalise((array) $r))->all();
            $new = $rows(null)->map(fn ($r) => RowHasher::normalise((array) $r))->all();
            $oldHash = RowHasher::hash($old);
            $newHash = RowHasher::hash($new);
            $out[] = ['section' => $name, 'old_rows' => count($old), 'new_rows' => count($new), 'old_hash' => $oldHash, 'new_hash' => $newHash, 'match' => $oldHash === $newHash];
        }

        return $out;
    }
}
