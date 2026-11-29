<?php

namespace App\Amazon\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Saves product unit specs (spec 7.3: what one unit is, so per-unit prices
 * compare across pack sizes). A spec is valid from a date; saving a changed
 * spec on a later day closes the current one and starts a new one, so past
 * comparisons keep the spec they used.
 */
final class UnitSpecs
{
    public const FIELDS = ['form', 'flavour', 'gtin', 'unit_basis', 'units_per_pack', 'total_servings', 'total_volume_ml', 'net_weight_g', 'ship_weight_g'];

    public const FORMS = ['tub', 'stick pack', 'RTD', 'bar', 'capsule', 'other'];

    public const BASES = ['serving', 'ml', 'gram'];

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'form' => ['nullable', Rule::in(self::FORMS)],
            'flavour' => ['nullable', 'string', 'max:80'],
            'gtin' => ['nullable', 'regex:/^\d{8,14}$/'],
            'unit_basis' => ['nullable', Rule::in(self::BASES)],
            'units_per_pack' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'total_servings' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'total_volume_ml' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'net_weight_g' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'ship_weight_g' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $values  validated, keyed by FIELDS
     * @return string saved, unchanged or created
     */
    public static function save(string $asin, array $values, ?int $userId): string
    {
        $values = array_map(fn ($v) => $v === '' ? null : $v, array_intersect_key($values, array_flip(self::FIELDS)));
        $today = now()->format('Y-m-d');
        $current = DB::table('product_unit_specs')->where('asin', $asin)->whereNull('valid_to')->orderByDesc('id')->first();
        $productId = DB::table('products')->where('asin', $asin)->value('id');
        $familyId = self::familyId($asin);

        if ($current !== null) {
            $changed = collect(self::FIELDS)->contains(fn ($f) => (string) ($current->{$f} ?? '') !== (string) ($values[$f] ?? '') && ! (is_numeric($current->{$f}) && is_numeric($values[$f] ?? null) && (float) $current->{$f} == (float) $values[$f]));
            if (! $changed) {
                return 'unchanged';
            }
            if (substr((string) $current->valid_from, 0, 10) === $today) {
                DB::table('product_unit_specs')->where('id', $current->id)->update($values + ['product_id' => $productId, 'family_id' => $familyId, 'updated_by' => $userId, 'updated_at' => now()]);

                return 'saved';
            }
            DB::table('product_unit_specs')->where('id', $current->id)->update(['valid_to' => now()->subDay()->format('Y-m-d'), 'updated_at' => now()]);
        }

        DB::table('product_unit_specs')->insert(array_merge(['asin' => $asin, 'product_id' => $productId, 'family_id' => $familyId], array_fill_keys(self::FIELDS, null), $values, [
            'valid_from' => $today, 'valid_to' => null, 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]));

        return $current === null ? 'created' : 'saved';
    }

    /** The product-line group this ASIN belongs to, if any. */
    public static function familyId(string $asin): ?int
    {
        $id = DB::table('product_group_members')->join('product_groups', 'product_groups.id', '=', 'product_group_members.group_id')
            ->join('product_group_dimensions', 'product_group_dimensions.id', '=', 'product_groups.dimension_id')
            ->where('product_group_dimensions.slug', config('catalog.family_dimension'))->where('product_group_members.asin', $asin)
            ->value('product_groups.id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Suggestions for an empty form from the old app's groups: the Format
     * and Flavour dimensions.
     *
     * @return array{form: ?string, flavour: ?string}
     */
    public static function suggestions(string $asin): array
    {
        $groups = DB::table('product_group_members')->join('product_groups', 'product_groups.id', '=', 'product_group_members.group_id')
            ->join('product_group_dimensions', 'product_group_dimensions.id', '=', 'product_groups.dimension_id')
            ->where('product_group_members.asin', $asin)->pluck('product_groups.name', 'product_group_dimensions.slug');

        $format = strtolower((string) ($groups['format'] ?? ''));
        $form = match (true) {
            str_contains($format, 'stick') => 'stick pack',
            str_contains($format, 'tub') || str_contains($format, 'powder') => 'tub',
            str_contains($format, 'rtd') || str_contains($format, 'ready') || str_contains($format, 'can') || str_contains($format, 'bottle') => 'RTD',
            str_contains($format, 'bar') => 'bar',
            default => null,
        };

        return ['form' => $form, 'flavour' => $groups['flavour'] ?? null];
    }

    /**
     * Reads an uploaded CSV with a header row naming `asin` and any of FIELDS.
     *
     * @return array{saved: int, unchanged: int, errors: list<string>}
     */
    public static function importCsv(string $path, ?int $userId): array
    {
        $out = ['saved' => 0, 'unchanged' => 0, 'errors' => []];
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return $out + ['errors' => ['The file could not be read.']];
        }
        $header = fgetcsv($handle);
        $header = array_map(fn ($h) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header ?: []);
        if (! in_array('asin', $header, true)) {
            fclose($handle);
            $out['errors'][] = 'The first row must name the columns, with one called "asin".';

            return $out;
        }

        $line = 1;
        while (($cells = fgetcsv($handle)) !== false) {
            $line++;
            if ($cells === [null] || $cells === []) {
                continue;
            }
            $row = array_combine(array_slice($header, 0, count($cells)), array_slice($cells, 0, count($header)));
            $asin = strtoupper(trim((string) ($row['asin'] ?? '')));
            if (! preg_match('/^[A-Z0-9]{10}$/', $asin)) {
                $out['errors'][] = "Row {$line}: \"{$asin}\" is not an ASIN.";

                continue;
            }
            $values = array_map(fn ($v) => is_string($v) ? trim($v) : $v, array_intersect_key($row, array_flip(self::FIELDS)));
            $validator = validator($values, self::rules());
            if ($validator->fails()) {
                $out['errors'][] = "Row {$line} ({$asin}): ".$validator->errors()->first();

                continue;
            }
            // A column left out of the file keeps its current value.
            $current = (array) (DB::table('product_unit_specs')->where('asin', $asin)->whereNull('valid_to')->first() ?? []);
            $merged = array_intersect_key($current, array_flip(self::FIELDS));
            $result = self::save($asin, $values + $merged, $userId);
            $result === 'unchanged' ? $out['unchanged']++ : $out['saved']++;
        }
        fclose($handle);

        return $out;
    }
}
