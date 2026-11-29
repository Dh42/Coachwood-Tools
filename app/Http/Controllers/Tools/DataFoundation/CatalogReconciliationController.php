<?php

namespace App\Http\Controllers\Tools\DataFoundation;

use App\Amazon\Catalog\CatalogReconciliation;
use App\Amazon\Catalog\UnitSpecs;
use App\Cutover\Cutover;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Catalog Reconciliation (spec 12.3): every ASIN from every source and
 * where it is missing, plus unit spec editing (spec 7.3). Products are
 * edited on the Products page once the `products` group moves.
 */
class CatalogReconciliationController extends Controller
{
    public function index(Request $request, CatalogReconciliation $reconciliation): View
    {
        $flag = array_key_exists((string) $request->query('flag'), CatalogReconciliation::FLAGS) ? (string) $request->query('flag') : null;
        $status = in_array($request->query('status'), ['active', 'inactive', 'untracked'], true) ? (string) $request->query('status') : null;
        $search = trim((string) $request->query('q', ''));

        $all = $reconciliation->rows();
        $counts = collect(CatalogReconciliation::FLAGS)->map(fn ($label, $key) => $all->filter(fn ($r) => in_array($key, $r->flags, true))->count());
        $rows = $all
            ->when($flag !== null, fn ($c) => $c->filter(fn ($r) => in_array($flag, $r->flags, true)))
            ->when($status !== null, fn ($c) => $c->where('status', $status))
            ->when($search !== '', fn ($c) => $c->filter(fn ($r) => str_contains(strtolower($r->asin.' '.$r->title.' '.$r->sku), strtolower($search))))
            ->values();

        return view('tools.catalog-reconciliation.index', [
            'rows' => $rows,
            'total' => $all->count(),
            'counts' => $counts,
            'flags' => CatalogReconciliation::FLAGS,
            'filters' => compact('flag', 'status', 'search'),
            'refreshedAt' => DB::table('catalog_asins')->max('updated_at'),
            'productsEditable' => Cutover::hasMoved('products') && $request->user()->can('tool.products'),
        ]);
    }

    public function edit(string $asin): View
    {
        abort_unless(preg_match('/^[A-Z0-9]{10}$/', $asin) === 1, 404);
        $product = DB::table('products')->where('asin', $asin)->first();
        abort_if($product === null && ! DB::table('catalog_asins')->where('asin', $asin)->exists(), 404);

        $spec = DB::table('product_unit_specs')->where('asin', $asin)->whereNull('valid_to')->orderByDesc('id')->first();

        return view('tools.catalog-reconciliation.unit-spec', [
            'asin' => $asin,
            'product' => $product,
            'spec' => $spec,
            'suggested' => $spec === null ? UnitSpecs::suggestions($asin) : [],
            'history' => DB::table('product_unit_specs')->where('asin', $asin)->whereNotNull('valid_to')->orderByDesc('valid_from')->limit(10)->get(),
            'forms' => UnitSpecs::FORMS,
            'bases' => UnitSpecs::BASES,
        ]);
    }

    public function update(Request $request, string $asin): RedirectResponse
    {
        abort_unless(preg_match('/^[A-Z0-9]{10}$/', $asin) === 1, 404);
        $values = $request->validate(UnitSpecs::rules());
        $result = UnitSpecs::save($asin, $values + array_fill_keys(UnitSpecs::FIELDS, null), $request->user()->id);

        return redirect()->route('tools.catalog-reconciliation.unit-spec.edit', $asin)
            ->with('status', $result === 'unchanged' ? __('Nothing changed.') : __('Unit spec saved.'));
    }

    public function upload(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);
        $result = UnitSpecs::importCsv($request->file('file')->getRealPath(), $request->user()->id);

        $message = __(':saved saved, :same unchanged.', ['saved' => $result['saved'], 'same' => $result['unchanged']]);
        $redirect = redirect()->route('tools.catalog-reconciliation.index')->with('status', $message);

        return $result['errors'] === [] ? $redirect : $redirect->with('warning', __(':n row(s) skipped: ', ['n' => count($result['errors'])]).implode(' ', array_slice($result['errors'], 0, 5)));
    }
}
