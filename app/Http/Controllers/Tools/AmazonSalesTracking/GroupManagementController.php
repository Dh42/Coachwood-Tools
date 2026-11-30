<?php

namespace App\Http\Controllers\Tools\AmazonSalesTracking;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductGroupDimension;
use App\Models\ProductGroupMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Group management — dimensions, groups within each, and per-group
 * membership. Manual edits here always write `assigned_by = manual`
 * (GroupSeeder never overwrites those, see its own class docblock), and
 * every mutation is logged via `activity('admin')`, matching
 * Admin\ToolController's own established convention for this app even
 * though this isn't an admin-only screen.
 */
class GroupManagementController extends Controller
{
    public function index(): View
    {
        $dimensions = ProductGroupDimension::with(['groups' => function ($q) {
            $q->orderBy('sort_order')->orderBy('name')->withCount('members');
        }])->orderBy('sort_order')->get();

        return view('tools.amazon-sales-tracking.groups', ['dimensions' => $dimensions]);
    }

    public function storeDimension(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64'],
        ]);

        $slug = Str::slug($validated['name']);
        if (ProductGroupDimension::where('slug', $slug)->exists()) {
            return back()->withErrors(['name' => 'A dimension with this name already exists.']);
        }

        $dimension = ProductGroupDimension::create([
            'slug' => $slug,
            'name' => $validated['name'],
            'sort_order' => (ProductGroupDimension::max('sort_order') ?? 0) + 1,
        ]);

        activity('admin')->causedBy($request->user())->performedOn($dimension)->log('Product group dimension created');

        return back()->with('status', "Dimension \"{$dimension->name}\" created.");
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'dimension_id' => ['required', 'integer', 'exists:product_group_dimensions,id'],
            'name' => ['required', 'string', 'max:128'],
        ]);

        $slug = Str::slug($validated['name']);
        if (ProductGroup::where('dimension_id', $validated['dimension_id'])->where('slug', $slug)->exists()) {
            return back()->withErrors(['name' => 'A group with this name already exists in this dimension.']);
        }

        $group = ProductGroup::create([
            'dimension_id' => $validated['dimension_id'],
            'slug' => $slug,
            'name' => $validated['name'],
            'sort_order' => (ProductGroup::where('dimension_id', $validated['dimension_id'])->max('sort_order') ?? 0) + 1,
        ]);

        activity('admin')->causedBy($request->user())->performedOn($group)->log('Product group created');

        return back()->with('status', "Group \"{$group->name}\" created.");
    }

    public function show(ProductGroup $group, Request $request): View
    {
        $group->load('dimension');

        $members = $group->members()->with('product')->get()
            ->sortByDesc(fn (ProductGroupMember $m) => $m->product?->title ?? '')
            ->values();

        $search = $request->string('q')->value();
        $candidateQuery = Product::query()
            ->whereNotIn('asin', $group->members()->pluck('asin'))
            ->orderBy('title');
        if ($search !== '') {
            $candidateQuery->where(fn ($q) => $q->where('asin', 'like', "%{$search}%")
                ->orWhere('sku', 'like', "%{$search}%")
                ->orWhere('title', 'like', "%{$search}%"));
        }
        $candidates = $candidateQuery->limit(200)->get();

        // Every OTHER group each candidate already belongs to, per the
        // brief's own "showing which other groups each product already
        // belongs to" requirement — one query, not N+1 per candidate row.
        $otherMemberships = ProductGroupMember::whereIn('asin', $candidates->pluck('asin'))
            ->with('group.dimension')
            ->get()
            ->groupBy('asin');

        return view('tools.amazon-sales-tracking.group-show', [
            'group' => $group,
            'members' => $members,
            'candidates' => $candidates,
            'otherMemberships' => $otherMemberships,
            'search' => $search,
        ]);
    }

    public function update(ProductGroup $group, Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $slug = Str::slug($validated['name']);
        if ($slug !== $group->slug && ProductGroup::where('dimension_id', $group->dimension_id)->where('slug', $slug)->exists()) {
            return back()->withErrors(['name' => 'A group with this name already exists in this dimension.']);
        }

        $group->update([
            'name' => $validated['name'],
            'slug' => $slug,
            'sort_order' => $validated['sort_order'] ?? $group->sort_order,
        ]);

        activity('admin')->causedBy($request->user())->performedOn($group)->log('Product group renamed');

        return back()->with('status', "Group renamed to \"{$group->name}\".");
    }

    public function destroy(ProductGroup $group, Request $request): RedirectResponse
    {
        $dimension = $group->dimension;
        activity('admin')->causedBy($request->user())->performedOn($group)->log("Product group \"{$group->name}\" deleted");
        $group->delete(); // its members go too (ProductGroup::booted, found issue 46)

        return redirect()->route('tools.amazon-sales-tracking.groups.index')
            ->with('status', "Group \"{$group->name}\" deleted.");
    }

    public function addMembers(ProductGroup $group, Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'asins' => ['required', 'array', 'min:1'],
            'asins.*' => ['string', 'exists:products,asin'],
        ]);

        foreach ($validated['asins'] as $asin) {
            ProductGroupMember::updateOrCreate(
                ['group_id' => $group->id, 'asin' => $asin],
                ['assigned_by' => 'manual']
            );
        }

        activity('admin')->causedBy($request->user())->performedOn($group)
            ->withProperties(['asins' => $validated['asins']])
            ->log(count($validated['asins']).' product(s) added to group');

        return back()->with('status', count($validated['asins']).' product(s) added.');
    }

    public function removeMember(ProductGroup $group, string $asin, Request $request): RedirectResponse
    {
        $deleted = $group->members()->where('asin', $asin)->delete();

        if ($deleted > 0) {
            activity('admin')->causedBy($request->user())->performedOn($group)
                ->withProperties(['asin' => $asin])
                ->log('Product removed from group');
        }

        return back()->with('status', $deleted > 0 ? 'Product removed from group.' : 'That product was not in this group.');
    }

    public function products(Request $request): View
    {
        $unassignedDimensionSlug = $request->string('unassigned_in')->value();
        $search = $request->string('q')->value();

        $products = Product::with(['groupMemberships.group.dimension', 'catalogAttributes'])
            ->whereHas('catalogAttributes', fn ($q) => $q->where('is_parent', false))
            ->orderBy('title')
            ->get();

        if ($search !== '') {
            $products = $products->filter(fn (Product $p) => str_contains(mb_strtolower($p->asin), mb_strtolower($search))
                || str_contains(mb_strtolower((string) $p->sku), mb_strtolower($search))
                || str_contains(mb_strtolower($p->title), mb_strtolower($search)));
        }

        if ($unassignedDimensionSlug !== '') {
            $products = $products->filter(fn (Product $p) => ! $p->groupMemberships->contains(
                fn ($m) => $m->group->dimension->slug === $unassignedDimensionSlug
            ));
        }

        return view('tools.amazon-sales-tracking.products', [
            'products' => $products->values(),
            'dimensions' => ProductGroupDimension::where('slug', '!=', 'tags')->orderBy('sort_order')->get(),
            'unassignedDimensionSlug' => $unassignedDimensionSlug,
            'search' => $search,
        ]);
    }
}
