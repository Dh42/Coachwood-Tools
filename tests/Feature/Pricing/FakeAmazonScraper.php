<?php

namespace Tests\Feature\Pricing;

use App\Services\PriceMonitor\AmazonScraperProvider;
use RuntimeException;

/**
 * Stands in for the Amazon.ca scraper's network calls, so nothing reaches
 * Amazon. Parsing is the real code. A named class rather than an anonymous
 * one, so other tests can reuse it.
 */
class FakeAmazonScraper extends AmazonScraperProvider
{
    /** @var list<string> the ASINs asked for, across instances */
    public static array $fetched = [];

    /** @param  array<string, string>  $pages  ASIN => HTML; any other ASIN gets $default */
    public function __construct(private string $default, private array $pages = [], private bool $cookieFails = false)
    {
        parent::__construct();
    }

    public function cookieForPostalCode(string $postal): string
    {
        if ($this->cookieFails) {
            throw new RuntimeException('made-up failure');
        }

        return 'made-up=cookie';
    }

    public function fetchHtml(array $asins, string $cookie = ''): array
    {
        self::$fetched = [...self::$fetched, ...$asins];

        return array_combine($asins, array_map(fn (string $asin) => $this->pages[$asin] ?? $this->default, $asins));
    }
}
