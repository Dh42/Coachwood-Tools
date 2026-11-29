<?php

namespace App\Amazon\Ingestion;

/** Sends a FetchRequest to Amazon. Bound to AmazonFetcher; tests bind a fake. */
interface Fetcher
{
    public function fetch(FetchRequest $request): FetchResult;
}
