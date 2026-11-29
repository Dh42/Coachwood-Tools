<?php

namespace App\Http\Controllers\Tools;

use App\Cutover\Cutover;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductCasePackHistory;
use App\Services\AmazonSalesTracking\CatalogImportService;
use App\Services\AmazonSalesTracking\GroupSeeder;
use App\Services\PriceMonitor\VendorCentralCatalogImportParser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Products (`/tools/products`): the Vendor Central product list, ported from
 * the old Price Monitor's products page with its rules unchanged (decision
 * 2026-11-29: product editing moves here). Add, edit, retire and the
 * Vendor Central catalog import.
 *
 * Read-only until the `products` cutover group moves: before that,
 * legacy:import-products copies the old app's list over this one nightly,
 * so an edit here would be lost.
 */
class ProductController extends Controller
{
    public function index(Request $request): View
    {
        $products = Product::orderByDesc('active')->orderBy('title')->get();

        return view('tools.products.index', [
            'products' => $products,
            'casePacks' => $this->casePacks(),
            'editable' => Cutover::hasMoved('products'),
            'prefill' => preg_match('/^[A-Z0-9]{10}$/', strtoupper((string) $request->query('asin'))) ? strtoupper((string) $request->query('asin')) : null,
            'updatedAt' => Product::max('updated_at'),
        ]);
    }

    public function edit(Product $product): View
    {
        return view('tools.products.edit', [
            'product' => $product,
            'casePack' => $product->currentCasePack(),
            'editable' => Cutover::hasMoved('products'),
            'groups' => DB::table('product_group_members')->join('product_groups', 'product_groups.id', '=', 'product_group_members.group_id')
                ->join('product_group_dimensions', 'product_group_dimensions.id', '=', 'product_groups.dimension_id')
                ->where('product_group_members.asin', $product->asin)->orderBy('product_group_dimensions.sort_order')
                ->get(['product_group_dimensions.name as dimension', 'product_groups.name as group']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($refused = $this->refuseUntilMoved()) {
            return $refused;
        }
        $validated = $this->validateProduct($request);

        $product = Product::create($validated);
        $this->maybeUpdateCasePack($product->asin, $request->integer('case_pack') ?: null);

        return redirect()->route('tools.products.index')->with('status', "Added {$product->asin}: {$product->title}.");
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        if ($refused = $this->refuseUntilMoved()) {
            return $refused;
        }
        $validated = $this->validateProduct($request, $product);

        $product->update($validated);
        $this->maybeUpdateCasePack($product->asin, $request->integer('case_pack') ?: null);

        return redirect()->route('tools.products.index')->with('status', "Updated {$product->asin}.");
    }

    /**
     * Imports a real, unmodified Vendor Central bulk listing export, as the
     * old app did: matched by ASIN, refreshing SKU (never blanking it), title,
     * type, list price and cost; never touching `active` or `cogs` (A.3). A
     * new row is active only if it has a SKU. Also refreshes the catalog
     * attributes and seeds the product groups from the same parse.
     */
    public function import(Request $request, VendorCentralCatalogImportParser $parser, CatalogImportService $catalogImportService, GroupSeeder $groupSeeder): RedirectResponse
    {
        if ($refused = $this->refuseUntilMoved()) {
            return $refused;
        }
        $request->validate(['catalog_file' => ['required', 'file', 'extensions:xlsm,xlsx']]);

        $rows = $parser->parse($request->file('catalog_file')->getRealPath());

        if (empty($rows)) {
            return redirect()->route('tools.products.index')
                ->with('error', 'No product rows found in that file. Check it\'s a real, unmodified Vendor Central bulk listing export.');
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            if (strlen((string) $row['sku']) > 40 || strlen($row['product_type']) > 60 || strlen($row['asin']) > 20) {
                $skipped++;

                continue;
            }

            $product = Product::where('asin', $row['asin'])->first();

            if ($product) {
                // A blank SKU in the file never erases the one on file.
                $product->update([
                    'sku' => $row['sku'] ?? $product->sku, 'title' => $row['title'], 'type' => $row['product_type'],
                    'list_price' => $row['list_price'], 'cost' => $row['cost'],
                ]);
                $updated++;
            } else {
                Product::create([
                    'asin' => $row['asin'], 'sku' => $row['sku'], 'title' => $row['title'], 'type' => $row['product_type'],
                    'list_price' => $row['list_price'], 'cost' => $row['cost'], 'active' => $row['sku'] !== null,
                ]);
                $created++;
            }
        }

        $catalogImportService->syncCatalogAttributes($rows);
        $seedResult = $groupSeeder->seed($rows);

        $message = "Import complete: {$created} new product(s) added, {$updated} updated.";
        if ($skipped > 0) {
            $message .= " {$skipped} row(s) skipped (a field was too long to be a real product).";
        }
        if ($seedResult['unresolved'] !== []) {
            $message .= ' '.count($seedResult['unresolved']).' product(s) need manual grouping.';
        }

        return redirect()->route('tools.products.index')->with('status', $message);
    }

    public function toggleActive(Product $product): RedirectResponse
    {
        if ($refused = $this->refuseUntilMoved()) {
            return $refused;
        }
        // Every active-product loop assumes a SKU, so a SKU-less product can't be reactivated (old app, 2026-09-25).
        if (! $product->active && blank($product->sku)) {
            return redirect()->route('tools.products.index')->with(
                'error',
                "Can't reactivate {$product->asin}: it has no SKU. Edit the product to add its vendor SKU first."
            );
        }

        $product->update(['active' => ! $product->active]);

        return redirect()->route('tools.products.index')->with(
            'status',
            $product->active
                ? "Reactivated {$product->asin}."
                : "Deactivated {$product->asin}. Its history is kept."
        );
    }

    private function refuseUntilMoved(): ?RedirectResponse
    {
        if (Cutover::hasMoved('products')) {
            return null;
        }

        return redirect()->route('tools.products.index')->with('error', 'Products are still copied from the old app every night, so a change here would be lost. Edit them in the old app until the products group moves (`cutover:move products`).');
    }

    private function validateProduct(Request $request, ?Product $product = null): array
    {
        $validated = $request->validate([
            'asin' => ['required', 'string', 'max:20', Rule::unique('products', 'asin')->ignore($product)],
            'sku' => ['required', 'string', 'max:40'],
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'max:60'],
            'list_price' => ['nullable', 'numeric', 'min:0'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'cogs' => ['nullable', 'numeric', 'min:0'],
            'case_pack' => ['nullable', 'integer', 'min:1'],
        ]);

        $validated['asin'] = strtoupper($validated['asin']);
        // Amazon's product types are UPPER_SNAKE_CASE; a typed space would make cdq:sync-schemas 404 every night.
        $validated['type'] = strtoupper(preg_replace('/\s+/', '_', trim($validated['type'])));
        unset($validated['case_pack']);

        return $validated;
    }

    /** A new effective-dated case pack row, only when the value changed. */
    private function maybeUpdateCasePack(string $asin, ?int $newValue): void
    {
        if ($newValue === null) {
            return;
        }

        $current = ProductCasePackHistory::where('asin', $asin)
            ->whereDate('effective_from', '<=', today())
            ->orderByDesc('effective_from')
            ->value('case_pack');

        if ($current === $newValue) {
            return;
        }

        ProductCasePackHistory::create([
            'asin' => $asin,
            'case_pack' => $newValue,
            'effective_from' => today(),
            'created_by' => request()->user()?->name,
        ]);
    }

    /** @return Collection<string, int> asin => case pack in effect today */
    private function casePacks(): Collection
    {
        return ProductCasePackHistory::query()
            ->whereDate('effective_from', '<=', today())
            ->orderByDesc('effective_from')
            ->get()
            ->unique('asin')
            ->pluck('case_pack', 'asin');
    }
}
