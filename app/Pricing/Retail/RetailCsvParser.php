<?php

namespace App\Pricing\Retail;

use App\Deductions\RemittanceUploadParser;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Throwable;

/**
 * Reads the two retailer price files (spec 10.4), CSV or Excel, with the
 * header in the first row. Column names are matched loosely (case, spaces and
 * punctuation ignored).
 *
 * - Costco: item_number, title, warehouse_regular, and optionally
 *   units_per_pack, warehouse_promo, promo_start, promo_end, costco_ca_price
 *   and url.
 * - Any retailer: retailer, title, regular_price and url (the evidence), and
 *   optionally channel, retailer_product_id, units_per_pack, promo_price,
 *   promo_start, promo_end, observed_at, region, sku and gtin.
 *
 * A file with a missing column, or any row that can't be read, is refused
 * whole, with the reasons, so a file is never half imported.
 */
final class RetailCsvParser
{
    public const COSTCO_REQUIRED = ['item_number', 'title', 'warehouse_regular'];

    public const COSTCO_OPTIONAL = ['units_per_pack', 'warehouse_promo', 'promo_start', 'promo_end', 'costco_ca_price', 'url'];

    public const RETAIL_REQUIRED = ['retailer', 'title', 'regular_price', 'url'];

    public const RETAIL_OPTIONAL = ['channel', 'retailer_product_id', 'units_per_pack', 'promo_price', 'promo_start', 'promo_end', 'observed_at', 'region', 'sku', 'gtin'];

    private const CHANNELS = ['online', 'warehouse', 'store'];

    private const PROVINCES = ['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'NT', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT'];

    /** @return list<array<string, mixed>> */
    public function costco(string $path): array
    {
        return $this->read($path, self::COSTCO_REQUIRED, self::COSTCO_OPTIONAL, function (array $v, int $line, array &$errors) {
            $regular = $this->price($v['warehouse_regular'], 'warehouse_regular', $line, $errors);
            $item = [
                'item_number' => mb_substr($v['item_number'], 0, 80),
                'title' => mb_substr($v['title'], 0, 255),
                'units_per_pack' => $this->count($v['units_per_pack'] ?? '', $line, $errors),
                'warehouse_regular' => $regular,
                'warehouse_promo' => $this->price($v['warehouse_promo'] ?? '', 'warehouse_promo', $line, $errors, optional: true),
                'promo_start' => $this->date($v['promo_start'] ?? '', 'promo_start', $line, $errors),
                'promo_end' => $this->date($v['promo_end'] ?? '', 'promo_end', $line, $errors),
                'costco_ca_price' => $this->price($v['costco_ca_price'] ?? '', 'costco_ca_price', $line, $errors, optional: true),
                'url' => $this->url($v['url'] ?? '', $line, $errors, optional: true),
            ];
            if ($item['item_number'] === '' || $item['title'] === '') {
                $errors[] = __('Row :n: item number and title are needed.', ['n' => $line]);
            }

            return $item;
        });
    }

    /** @return list<array<string, mixed>> */
    public function retail(string $path): array
    {
        return $this->read($path, self::RETAIL_REQUIRED, self::RETAIL_OPTIONAL, function (array $v, int $line, array &$errors) {
            $channel = mb_strtolower($v['channel'] ?? '') ?: 'online';
            if (! in_array($channel, self::CHANNELS, true)) {
                $errors[] = __('Row :n: channel must be online, warehouse or store.', ['n' => $line]);
            }
            $region = mb_strtoupper($v['region'] ?? '') ?: null;
            if ($region !== null && ! in_array($region, self::PROVINCES, true)) {
                $errors[] = __('Row :n: region must be a province code, such as ON.', ['n' => $line]);
            }
            $observed = $this->date($v['observed_at'] ?? '', 'observed_at', $line, $errors);
            $row = [
                'retailer' => mb_substr($v['retailer'], 0, 60),
                'channel' => $channel,
                'title' => mb_substr($v['title'], 0, 255),
                'url' => $this->url($v['url'], $line, $errors),
                'retailer_product_id' => mb_substr($v['retailer_product_id'] ?? '', 0, 80) ?: null,
                'units_per_pack' => $this->count($v['units_per_pack'] ?? '', $line, $errors),
                'sku' => mb_substr($v['sku'] ?? '', 0, 80) ?: null,
                'gtin' => mb_substr($v['gtin'] ?? '', 0, 20) ?: null,
                'regular_price' => $this->price($v['regular_price'], 'regular_price', $line, $errors),
                'promo_price' => $this->price($v['promo_price'] ?? '', 'promo_price', $line, $errors, optional: true),
                'promo_start' => $this->date($v['promo_start'] ?? '', 'promo_start', $line, $errors),
                'promo_end' => $this->date($v['promo_end'] ?? '', 'promo_end', $line, $errors),
                'region' => $region,
                'observed_at' => $observed === null ? null : $observed.' 12:00:00',
            ];
            if ($row['retailer'] === '' || $row['title'] === '') {
                $errors[] = __('Row :n: retailer and title are needed.', ['n' => $line]);
            }
            if ($observed !== null && $observed > today()->toDateString()) {
                $errors[] = __('Row :n: observed_at is in the future.', ['n' => $line]);
            }

            return $row;
        });
    }

    /**
     * @param  list<string>  $required
     * @param  list<string>  $optional
     * @return list<array<string, mixed>>
     */
    private function read(string $path, array $required, array $optional, callable $row): array
    {
        try {
            $rows = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        } catch (Throwable) {
            throw new RuntimeException(__('The file couldn\'t be read as CSV or Excel.'));
        }

        $header = array_map(fn ($c) => self::normalise((string) $c), $rows[0] ?? []);
        $missing = array_values(array_diff($required, $header));
        if ($missing !== []) {
            throw new RuntimeException(__('Missing column(s): :missing. Columns found: :found.', [
                'missing' => implode(', ', $missing),
                'found' => implode(', ', array_filter($header)) ?: __('none'),
            ]));
        }
        $index = array_flip(array_intersect($header, [...$required, ...$optional]));

        $out = [];
        $errors = [];
        foreach (array_slice($rows, 1) as $i => $cells) {
            $values = array_map(fn ($col) => trim((string) ($cells[$col] ?? '')), $index);
            if (implode('', $values) === '') {
                continue;
            }
            $out[] = $row($values, $i + 2, $errors);
        }

        if ($errors !== []) {
            throw new RuntimeException(__('Nothing was imported. :errors', ['errors' => implode(' ', array_slice($errors, 0, 8)).(count($errors) > 8 ? ' '.__('And :n more.', ['n' => count($errors) - 8]) : '')]));
        }
        if ($out === []) {
            throw new RuntimeException(__('The file has no rows under its header.'));
        }

        return $out;
    }

    private function price(string $value, string $column, int $line, array &$errors, bool $optional = false): ?float
    {
        if ($value === '') {
            if (! $optional) {
                $errors[] = __('Row :n: :col is empty.', ['n' => $line, 'col' => $column]);
            }

            return null;
        }
        $number = RemittanceUploadParser::number($value);
        if ($number === null || $number <= 0 || $number > 100000) {
            $errors[] = __('Row :n: :col isn\'t a price.', ['n' => $line, 'col' => $column]);

            return null;
        }

        return round($number, 2);
    }

    private function count(string $value, int $line, array &$errors): ?int
    {
        if ($value === '') {
            return null;
        }
        if (! ctype_digit($value) || (int) $value < 1) {
            $errors[] = __('Row :n: units_per_pack must be a whole number.', ['n' => $line]);

            return null;
        }

        return (int) $value;
    }

    private function date(string $value, string $column, int $line, array &$errors): ?string
    {
        if ($value === '') {
            return null;
        }
        try {
            if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
                return CarbonImmutable::create(1899, 12, 30)->addDays((int) $value)->toDateString();
            }

            return CarbonImmutable::parse($value)->toDateString();
        } catch (Throwable) {
            $errors[] = __('Row :n: :col isn\'t a date.', ['n' => $line, 'col' => $column]);

            return null;
        }
    }

    private function url(string $value, int $line, array &$errors, bool $optional = false): ?string
    {
        if ($value === '' && $optional) {
            return null;
        }
        if (! preg_match('~^https?://\S+$~i', $value) || mb_strlen($value) > 500) {
            $errors[] = __('Row :n: url must be a web address (the evidence).', ['n' => $line]);

            return null;
        }

        return $value;
    }

    private static function normalise(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim($name))), '_');
    }
}
