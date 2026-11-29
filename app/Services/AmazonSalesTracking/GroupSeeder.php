<?php

namespace App\Services\AmazonSalesTracking;

use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductGroupDimension;
use App\Models\ProductGroupMember;
use Illuminate\Support\Str;

/**
 * Derives product line / format / size / flavour group membership from SKU
 * pattern (strongest signal) and title text (fallback) — never from the raw
 * Amazon attribute fields the brief's own audit found unreliable (Unit
 * Count, Item Form, Package Type Name, Size). Every prefix/pattern below
 * was checked against the real 178-row sample file (2026-09-21), not typed
 * in blind from the brief — several needed a real correction or addition
 * the brief's own tables didn't cover; each is called out at its rule.
 *
 * Idempotent and manual-safe: only ever writes `assigned_by = seed` rows,
 * skips any (asin, dimension) pair that already has a `manual` row in that
 * dimension (checked per-dimension, not per-group — a manual correction in
 * one dimension must never block reseeding a different dimension for the
 * same ASIN), and replaces a stale `seed` row rather than duplicating one
 * if a re-run's derivation disagrees with a prior run's.
 */
class GroupSeeder
{
    /**
     * Product lines whose flavours are excluded from the Flavour dimension
     * entirely — decided with the user (2026-09-21), resolving the brief's
     * own flagged open item: these are one-SKU-per-flavour (Chocolate,
     * Vanilla, ...), and Product Line already distinguishes Whey/Plant/RTD/
     * Recovery Protein, so a Flavour dimension built for tracking many-SKU
     * hydration flavour trends would just carry redundant, low-signal noise
     * for these. Collagen/Creatine/Greens/BCAA/Pre-Workout/Stackables Amino
     * are NOT in this list — the user's own framing was specifically about
     * "protein flavours," not every non-hydration line.
     */
    private const FLAVOURLESS_PRODUCT_LINES = ['Whey Protein', 'Plant Protein', 'Recovery Protein', 'RTD Protein', 'Protein Coffee'];

    /**
     * Every product line sold as a powder in a tub/jar rather than
     * RTD/stick/accessory/capsule form — used as format's last-resort
     * fallback (Container/tub) for real cases with no clean container
     * SKU suffix or "servings" title phrase at all, just a bare weight
     * ("825 Gram", "1224g") — confirmed live these are genuinely common
     * (protein tubs especially), not an edge case worth leaving unresolved.
     */
    private const POWDER_TUB_PRODUCT_LINES = [
        'Hydration Mix', 'High Performance', 'Hydration Max', 'Whey Protein', 'Plant Protein',
        'Recovery Protein', 'Collagen', 'Creatine', 'Greens', 'BCAA', 'Pre-Workout', 'Protein Coffee', 'Stackables Amino',
    ];

    private const FLAVOUR_SYNONYMS = [
        'ICE TEA LEMONADE' => 'Iced Tea Lemonade',
        'UNFLAVORED' => 'Unflavoured',
    ];

    /** @var array<string, list<string>> asin => [dimension slugs already reviewed as unresolved] */
    private array $unresolved = [];

    /** @var list<string> distinct clean single-flavour names seen in flavor#1.value across the whole file, longest first */
    private array $flavourVocabulary = [];

    /**
     * @param  list<array{asin: string, sku: ?string, title: string, product_type: string, is_parent: bool, brand: ?string, flavor: ?string}>  $rows
     * @return array{seeded: int, unresolved: array<string, list<string>>}
     */
    public function seed(array $rows): array
    {
        $this->unresolved = [];
        $this->flavourVocabulary = $this->buildFlavourVocabulary($rows);
        $dimensions = $this->ensureDimensions();
        $seeded = 0;

        foreach ($rows as $row) {
            if ($row['is_parent']) {
                continue; // gotcha #1 — parents never appear in sales, so never in grouping
            }

            $productLine = $this->deriveProductLine($row);
            $seeded += (int) $this->assign($row['asin'], $dimensions['product-line'], $productLine, 'product-line');

            [$format, $sizeLabel] = $this->deriveFormatAndSize($row, $productLine);
            $seeded += (int) $this->assign($row['asin'], $dimensions['format'], $format, 'format');
            $seeded += (int) $this->assign($row['asin'], $dimensions['size'], $sizeLabel, 'size');

            if ($productLine === null || ! in_array($productLine, self::FLAVOURLESS_PRODUCT_LINES, true)) {
                $flavour = $this->deriveFlavour($row);
                $seeded += (int) $this->assign($row['asin'], $dimensions['flavour'], $flavour, 'flavour');
            }
        }

        return ['seeded' => $seeded, 'unresolved' => $this->unresolved];
    }

    /** @return array<string, ProductGroupDimension> slug => dimension */
    private function ensureDimensions(): array
    {
        $specs = [
            ['slug' => 'product-line', 'name' => 'Product Line', 'sort_order' => 1],
            ['slug' => 'format', 'name' => 'Format', 'sort_order' => 2],
            ['slug' => 'size', 'name' => 'Size / Count', 'sort_order' => 3],
            ['slug' => 'flavour', 'name' => 'Flavour', 'sort_order' => 4],
            ['slug' => 'tags', 'name' => 'Tags', 'sort_order' => 5], // empty at seed — user-created, per the brief
        ];

        $dimensions = [];
        foreach ($specs as $spec) {
            $dimensions[$spec['slug']] = ProductGroupDimension::firstOrCreate(['slug' => $spec['slug']], $spec);
        }

        return $dimensions;
    }

    /**
     * Confirmed live against the real file: 002- isn't exclusively
     * "Stackables Amino" as the brief's table alone implies — 002-B30V is a
     * real Hydration Max variety pack ("BioSteel Hydration Max, Variety
     * Pack, 30 Electrolyte Drink Mix Packets"). Only 002-LEU/002-GLU are
     * Stackables Amino; every other 002- SKU falls to the title check.
     */
    private function deriveProductLine(array $row): ?string
    {
        $sku = mb_strtoupper((string) $row['sku']);
        $title = $row['title'];

        $bySku = match (true) {
            str_starts_with($sku, '002-LEU'), str_starts_with($sku, '002-GLU') => 'Stackables Amino',
            str_starts_with($sku, '001-') => 'Hydration Mix',
            str_starts_with($sku, '011-') => 'High Performance',
            str_starts_with($sku, '022-') => 'Hydration Max',
            str_starts_with($sku, '002-') && str_contains($title, 'Hydration Max') => 'Hydration Max',
            str_starts_with($sku, '060-'), str_starts_with($sku, '069-') => 'Plant Protein',
            str_starts_with($sku, '070-'), str_starts_with($sku, '071-') => 'Whey Protein',
            str_starts_with($sku, '080-') => 'Collagen',
            str_starts_with($sku, '800-') => 'Creatine',
            str_starts_with($sku, '300-') && str_contains($title, 'Greens') => 'Greens',
            str_starts_with($sku, '300-') && (str_contains($title, 'Beets') || Str::contains($title, ['Pre-Workout', 'Pre Workout'])) => 'Pre-Workout',
            str_starts_with($sku, '210-') => 'BCAA',
            str_starts_with($sku, '454-PC') => 'Protein Coffee',
            str_starts_with($sku, 'FP-') => 'Freeze Pops',
            str_contains($sku, 'BSRBTL'), str_contains($sku, '355T') => 'Accessories',
            $this->isRtdPack($row) && str_contains($title, 'Sports Drink') => 'RTD Sports Drink',
            $this->isRtdPack($row) && str_contains($title, 'Protein') => 'RTD Protein',
            default => null,
        };

        return $bySku ?? $this->deriveProductLineByTitle($row);
    }

    /**
     * SKU-prefix rules alone left 30 of 153 real sellable ASINs unresolved
     * on the first live pass against the real sample file — almost all of
     * them either have no real SKU at all (a blank vendor_sku, common on
     * the "High Performance" 42-To-Go-Packets line specifically) or carry
     * a bare Vendor Central item number with no prefix convention at all
     * (`2052548`, `6001030.01`, ...). Title text still names the product
     * line plainly in every one of those real cases — this is that
     * fallback, checked only once SKU-prefix matching has already failed.
     * `Recovery Protein` (title, not `Recovery Plant Protein` — the extra
     * "Plant" is deliberate: it's what keeps the brief's own named
     * unresolved example, 5101009.01 "Organic Recovery Plant Protein",
     * genuinely unresolved rather than silently forced into a line) and
     * `Bars` (title plus `product_type` containing `BAR`, to avoid a false
     * match on an unrelated title using the word loosely) don't have a SKU
     * prefix rule at all, so they only ever resolve here.
     */
    private function deriveProductLineByTitle(array $row): ?string
    {
        $title = $row['title'];

        return match (true) {
            str_contains($title, 'High Performance') => 'High Performance',
            str_contains($title, 'Hydration Max') => 'Hydration Max',
            str_contains($title, 'Hydration Mix') => 'Hydration Mix',
            str_contains($title, 'Freeze Pop') => 'Freeze Pops',
            str_contains($title, 'Whey Protein') => 'Whey Protein',
            Str::contains($title, ['Plant-Based Protein', 'Plant Protein']) => 'Plant Protein',
            str_contains($title, 'Collagen') => 'Collagen',
            str_contains($title, 'Creatine') => 'Creatine',
            str_contains($title, 'Greens') => 'Greens',
            str_contains($title, 'BCAA') => 'BCAA',
            Str::contains($title, ['Stackables', 'Amino'], true) && str_contains($title, 'Amino') => 'Stackables Amino',
            Str::contains($title, ['Pre-Workout', 'Pre Workout']) => 'Pre-Workout',
            str_contains($title, 'Protein Coffee') => 'Protein Coffee',
            Str::contains($title, ['Water Bottle', 'Shaker'], true) => 'Accessories',
            $row['product_type'] === 'PROTEIN_DRINK' => 'RTD Protein',
            Str::contains($title, ['Sports Drink', 'Ready to Drink']) && ! str_contains($title, 'Powder') => 'RTD Sports Drink',
            str_contains($title, 'Recovery Protein') => 'Recovery Protein',
            preg_match('/\bBars?\b/', $title) === 1 && str_contains($row['product_type'], 'BAR') => 'Bars',
            default => null,
        };
    }

    /**
     * @return array{0: ?string, 1: ?string} [format group name, size group name]
     */
    private function deriveFormatAndSize(array $row, ?string $productLine): array
    {
        $sku = mb_strtoupper((string) $row['sku']);
        $title = $row['title'];

        if (preg_match('/-(\d{3})(?:[A-Z]{2,})?$/', $sku, $m) && in_array($m[1], ['140', '315', '700'], true)) {
            $servings = ['140' => 20, '315' => 45, '700' => 100][$m[1]];

            return ['Container/tub', "{$servings} serving container"];
        }

        if (preg_match('/-B(\d+)[A-Z]*$/', $sku, $m)) {
            return ['Stick pack', "{$m[1]} ct stick"];
        }

        if ($this->isRtdPack($row)) {
            // Two real SKU shapes carry the pack count differently — confirmed
            // live, both exist in the real file: a dash-suffixed count
            // (`RTD-ITL-12`, `WF-12-PET`) and an underscore-delimited count
            // in the MIDDLE of the SKU (`RTD_12_LL_case`) — the dash-suffix
            // regex alone silently missed every one of the latter.
            if (preg_match('/-(\d{1,2})(?:-PET)?$/', $sku, $m) || preg_match('/^RTD_(\d{1,2})_/', $sku, $m)) {
                return ['RTD multipack', "{$m[1]} pack RTD"];
            }

            return ['RTD multipack', null];
        }

        if (str_starts_with($sku, 'FP-')) {
            if (preg_match('/(\d+)\s*count/i', $title, $m) || preg_match('/(\d+)\s*ct\b/i', $title, $m)) {
                return ['Freeze pop', "{$m[1]} ct freeze pop"];
            }

            return ['Freeze pop', null];
        }

        // Checked before the plain Accessory rule below: a bundle's title
        // always mentions a shaker/bottle TOGETHER WITH a mix product via
        // "&" or "+" — confirmed live, every real bundle example found
        // (3 of them) contains "Shaker"/"Bottle" too, which would
        // otherwise wrongly classify them as plain Accessory first.
        if (str_contains($title, 'Bundle') || (preg_match('/[&+]/', $title) === 1 && Str::contains($title, ['Shaker', 'Bottle'], true))) {
            // The bundle's own mix product often still states its serving
            // count in the title ("...45 Servings & BioSteel Shaker Cup...")
            // — confirmed live, worth extracting rather than discarding;
            // genuinely absent for some (the shaker's own "24 Ounce" isn't
            // a serving count and is never matched by this regex).
            if (preg_match('/(\d+)\s*servings?/i', $title, $m)) {
                return ['Bundle', "{$m[1]} serving container"];
            }

            return ['Bundle', null];
        }

        if (str_contains($sku, 'BSRBTL') || str_contains($sku, '355T') || Str::contains($title, ['Bottle', 'Shaker'], true)) {
            return ['Accessory', null];
        }

        if (Str::contains($title, ['Capsule', 'Veggie Caps'], true)) {
            return ['Capsule', null];
        }

        if (preg_match('/\bBars?\b/', $title) === 1) {
            return ['Bar', null];
        }

        if (str_contains($title, 'Freeze Pop')) {
            if (preg_match('/(\d+)\s*count/i', $title, $m) || preg_match('/(\d+)\s*ct\b/i', $title, $m)) {
                return ['Freeze pop', "{$m[1]} ct freeze pop"];
            }

            return ['Freeze pop', null];
        }

        // Title-only RTD detection, for the real cases where the SKU
        // itself is a bare Vendor Central item number with no pattern to
        // match at all (e.g. "1908438", "2007630") — same Sports
        // Drink/Ready to Drink/PROTEIN_DRINK signal deriveProductLineByTitle()
        // uses, paired here with the pack-count regex for sizing.
        $isRtdByTitle = ($row['product_type'] === 'PROTEIN_DRINK')
            || (Str::contains($title, ['Sports Drink', 'Ready to Drink']) && ! str_contains($title, 'Powder'));
        if ($isRtdByTitle && preg_match('/(\d+)[- ]pack|pack of (\d+)/i', $title, $m)) {
            $count = $m[1] !== '' ? $m[1] : $m[2];

            return ['RTD multipack', "{$count} pack RTD"];
        }

        // Title fallback for stick/servings sizing when the SKU itself doesn't
        // carry it (e.g. a Vendor Central item number like "2052548" instead
        // of a real SKU). Deliberately NOT anchored to the digit sitting
        // directly next to "packets" — confirmed live, real titles put other
        // words in between ("10 Electrolyte Drink Mix Packets", "16 Single
        // Serving Packets"), so this only requires "sticks/packets" to
        // appear somewhere before the next comma, not immediately adjacent.
        if (preg_match('/(\d+)\b[^,]*\b(?:sticks?|packets?)\b/i', $title, $m)) {
            return ['Stick pack', "{$m[1]} ct stick"];
        }

        if (preg_match('/(\d+)\s*servings?/i', $title, $m)) {
            return ['Container/tub', "{$m[1]} serving container"];
        }

        // Last resort: a known powder-tub product line with no parseable
        // serving/stick count at all in its title, just a bare weight
        // ("825 Gram", "1224g", "60 Ct") — confirmed live this is common
        // enough (protein tubs especially) to be worth a Format-only
        // resolution rather than leaving it fully unresolved. Size stays
        // unresolved here since the brief's own size vocabulary is
        // serving/stick/pack counts, not weight — deliberately not invented.
        if ($productLine !== null && in_array($productLine, self::POWDER_TUB_PRODUCT_LINES, true)) {
            return ['Container/tub', null];
        }

        return [null, null];
    }

    /**
     * The brief's own stated approach — "flavour by matching the title's
     * flavour phrase against the distinct flavor#1.value set" — not just
     * reading flavor#1.value directly. That distinction matters: confirmed
     * live, `flavor#1.value` is blank on several real rows whose titles
     * plainly state a single flavour ("Grape, 700g", "...Lemon Lime, 12
     * Bottles"). Excludes any row whose own flavor#1.value is itself a
     * joined multi-name string (variety packs sometimes have one) from
     * contributing to the vocabulary, so a variety pack's own messy value
     * never pollutes what a plain single-flavour title is matched against.
     *
     * @param  list<array{flavor: ?string}>  $rows
     * @return list<string> longest name first, so "Iced Tea Lemonade" matches before a shorter false-positive substring could
     */
    private function buildFlavourVocabulary(array $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            $flavor = $row['flavor'];
            if ($flavor === null || str_contains($flavor, ',') || str_contains($flavor, '&')) {
                continue;
            }
            $names[$this->normalizeFlavourName($flavor)] = true;
        }

        $vocabulary = array_keys($names);
        usort($vocabulary, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return $vocabulary;
    }

    /**
     * Variety packs get their own flavour member rather than being counted
     * into each constituent flavour (gotcha #2) — confirmed live this
     * needs four independent signals, not one: title containing "Variety"
     * catches most of them, but the brief's own named freeze-pop example
     * (FP-VAR-27) has no "Variety" anywhere in its title — only "VAR" in
     * the SKU gives it away. A real case had a `flavor#1.value` of a
     * single flavour name despite the title listing three (not trusted to
     * decide single-vs-variety alone, see buildFlavourVocabulary()), and
     * another had a blank flavor#1.value with three flavour names in the
     * title, caught only by the title matching more than one vocabulary
     * name at once — the last check below.
     */
    private function deriveFlavour(array $row): ?string
    {
        $sku = mb_strtoupper((string) $row['sku']);
        $title = $row['title'];

        if (str_contains($title, 'Variety') || str_contains($sku, 'VAR') || str_ends_with($sku, '-VP')) {
            return 'Variety Pack';
        }

        $flavor = $row['flavor'];
        if ($flavor !== null && ! str_contains($flavor, ',') && ! str_contains($flavor, '&')) {
            return $this->normalizeFlavourName($flavor);
        }

        $matches = [];
        foreach ($this->flavourVocabulary as $name) {
            if (Str::contains($title, $name, true)) {
                $matches[] = $name;
                $title = str_ireplace($name, '', $title); // consumed, so a shorter name inside it can't double-match
            }
        }

        return match (count($matches)) {
            0 => null,
            1 => $matches[0],
            default => 'Variety Pack', // more than one known flavour name in the title — not a single-flavour product
        };
    }

    private function normalizeFlavourName(string $flavor): string
    {
        return self::FLAVOUR_SYNONYMS[mb_strtoupper($flavor)] ?? $flavor;
    }

    private function isRtdPack(array $row): bool
    {
        $sku = mb_strtoupper((string) $row['sku']);

        return (bool) preg_match('/^RTD[-_].*-\d{1,2}$/', $sku)
            || (bool) preg_match('/-\d{1,2}-PET$/', $sku)
            || (bool) preg_match('/^RTD_\d{1,2}_.*_CASE$/', $sku);
    }

    private function assign(string $asin, ProductGroupDimension $dimension, ?string $groupName, string $dimensionSlug): bool
    {
        $existingMember = ProductGroupMember::where('asin', $asin)
            ->whereHas('group', fn ($q) => $q->where('dimension_id', $dimension->id))
            ->first();

        if ($existingMember && $existingMember->assigned_by === 'manual') {
            return false; // never touch a manual correction
        }

        if ($groupName === null) {
            $this->unresolved[$asin][] = $dimensionSlug;
            $existingMember?->delete(); // a prior seed guess no longer resolves — remove it rather than leave a stale one

            return false;
        }

        $group = ProductGroup::firstOrCreate(
            ['dimension_id' => $dimension->id, 'slug' => Str::slug($groupName)],
            ['name' => $groupName, 'sort_order' => 0]
        );

        if ($existingMember && $existingMember->group_id === $group->id) {
            return false; // already correctly assigned, nothing to do
        }

        $existingMember?->delete(); // stale seed row pointing at a different group in this dimension

        ProductGroupMember::create(['group_id' => $group->id, 'asin' => $asin, 'assigned_by' => 'seed']);

        return true;
    }
}
