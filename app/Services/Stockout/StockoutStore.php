<?php

namespace App\Services\Stockout;

use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * The Shopify stores Lost Sales runs for. BioSteel (BS) is the original
 * store, and its settings stay at the top level of config/stockout.php,
 * where they have always been. Every other store has its own block under
 * `stockout.stores`, and shares the few settings that are not about one
 * store (API version, the quantity states the sweep reads).
 *
 * Every Lost Sales table has a `store` column holding one of these keys.
 */
final class StockoutStore
{
    public const DEFAULT = 'BS';

    private const SHARED = ['api_version', 'tracked_states'];

    /** @return list<string> */
    public static function keys(): array
    {
        return [self::DEFAULT, ...array_keys(config('stockout.stores', []))];
    }

    /** The store's key, whatever case it was typed in. */
    public static function key(?string $store): string
    {
        $key = strtoupper(trim((string) ($store ?? self::DEFAULT)));

        if (! in_array($key, self::keys(), true)) {
            throw new InvalidArgumentException("Unknown Lost Sales store \"{$store}\". Stores: ".implode(', ', self::keys()).'.');
        }

        return $key;
    }

    public static function config(string $store, string $key, mixed $default = null): mixed
    {
        if ($store === self::DEFAULT) {
            return config("stockout.{$key}", $default);
        }

        $own = config("stockout.stores.{$store}", []);

        if (Arr::has($own, $key)) {
            return Arr::get($own, $key);
        }

        return in_array($key, self::SHARED, true) ? config("stockout.{$key}", $default) : $default;
    }

    public static function label(string $store): string
    {
        return $store === self::DEFAULT ? 'BioSteel' : (string) self::config($store, 'label', $store);
    }

    public static function toolSlug(string $store): string
    {
        return $store === self::DEFAULT ? 'biosteel-shopify-lost-sales' : (string) self::config($store, 'tool_slug');
    }

    /** The settings' names in `.env`, for error messages: STOCKOUT_ or STOCKOUT_CP_. */
    public static function envPrefix(string $store): string
    {
        return $store === self::DEFAULT ? 'STOCKOUT_' : "STOCKOUT_{$store}_";
    }
}
