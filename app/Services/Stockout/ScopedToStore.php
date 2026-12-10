<?php

namespace App\Services\Stockout;

/**
 * A Lost Sales service works for one store at a time: BioSteel unless
 * forStore() says otherwise. forStore() returns a copy, and takes the
 * services this one was built with (its Shopify client, its resolvers) to
 * the same store.
 */
trait ScopedToStore
{
    protected string $store = StockoutStore::DEFAULT;

    public function forStore(?string $store): static
    {
        $copy = clone $this;
        $copy->store = StockoutStore::key($store);

        foreach (get_object_vars($copy) as $name => $value) {
            if (is_object($value) && method_exists($value, 'forStore')) {
                $copy->{$name} = $value->forStore($copy->store);
            }
        }

        return $copy;
    }

    protected function setting(string $key, mixed $default = null): mixed
    {
        return StockoutStore::config($this->store, $key, $default);
    }
}
