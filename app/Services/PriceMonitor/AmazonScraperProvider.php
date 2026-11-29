<?php

namespace App\Services\PriceMonitor;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * Direct port of the legacy standalone tool's scraper — same XPath paths,
 * same bot-check strings, same cookie handshake. Ported verbatim rather than
 * "improved," since this logic is already proven against real Amazon.ca
 * traffic and any change here risks silently breaking a working scraper.
 *
 * Phase 2, step 1 (docs/phase-2-plan.md): not final, so tests can stand in
 * for the network; parse() is public, so saved pages can be tested; and
 * fetchHtml() returns the pages themselves, for pricing:capture-fixtures.
 * The fetching and parsing are unchanged.
 */
class AmazonScraperProvider implements PriceProvider
{
    private const BASE = 'https://www.amazon.ca/dp/';

    /** Rotated per request so every hit doesn't look identical. */
    private const AGENTS = [
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15',
        'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
    ];

    /** Buy-box price, most specific container first. */
    private const PRICE_PATHS = [
        '//div[@id="corePriceDisplay_desktop_feature_div"]//span[contains(@class,"priceToPay")]//span[@class="a-offscreen"]',
        '//div[@id="corePrice_feature_div"]//span[contains(@class,"priceToPay")]//span[@class="a-offscreen"]',
        '//div[@id="corePriceDisplay_desktop_feature_div"]//span[contains(@class,"a-price") and not(contains(@class,"a-text-price"))]/span[@class="a-offscreen"]',
        '//div[@id="corePrice_feature_div"]//span[contains(@class,"a-price") and not(contains(@class,"a-text-price"))]/span[@class="a-offscreen"]',
        '//div[@id="apex_desktop"]//span[contains(@class,"a-price") and not(contains(@class,"a-text-price"))]/span[@class="a-offscreen"]',
        '//span[@id="priceblock_ourprice"]',
        '//span[@id="priceblock_dealprice"]',
        '//div[@id="buybox"]//span[contains(@class,"a-price") and not(contains(@class,"a-text-price"))]/span[@class="a-offscreen"]',
    ];

    /** Strikethrough "was" price — Amazon's own idea of your list price. */
    /**
     * Found issue 38: the per-unit price ("$134.68 / kg") is also an
     * a-text-price, inside a pricePerUnit span. On a page with no list price
     * it was read as the list price; it's skipped now.
     */
    private const LIST_PATHS = [
        '//span[contains(@class,"basisPrice")]//span[@class="a-offscreen"]',
        '//div[@id="corePriceDisplay_desktop_feature_div"]//span[contains(@class,"a-text-price") and not(ancestor-or-self::*[contains(@class,"pricePerUnit") or contains(@class,"priceperunit")])]/span[@class="a-offscreen"]',
        '//div[@id="corePrice_feature_div"]//span[contains(@class,"a-text-price") and not(ancestor-or-self::*[contains(@class,"pricePerUnit") or contains(@class,"priceperunit")])]/span[@class="a-offscreen"]',
        '//span[@id="listPrice"]',
        '//span[@id="priceblock_listprice"]',
    ];

    private const SELLER_PATHS = [
        '//div[@id="merchantInfoFeature_feature_div"]//span[contains(@class,"offer-display-feature-text-message")]',
        '//a[@id="sellerProfileTriggerId"]',
        '//div[@id="merchant-info"]',
        '//div[@id="tabular-buybox"]//div[contains(@class,"tabular-buybox-text")][last()]',
        '//div[@id="fulfillerInfoFeature_feature_div"]//span[contains(@class,"offer-display-feature-text-message")]',
    ];

    /** The primary buy-box delivery promise carries its estimate as a data attribute — no text parsing needed. */
    private const DELIVERY_PATH = '//div[@id="mir-layout-DELIVERY_BLOCK-slot-PRIMARY_DELIVERY_MESSAGE_LARGE"]//span[@data-csa-c-delivery-time]';

    public function __construct(
        private readonly int $concurrency = 4,
        private readonly int $delayMs = 400,
        private readonly int $timeoutSeconds = 25
    ) {}

    public function fetch(array $asins, string $cookie = ''): array
    {
        $out = [];
        foreach (array_chunk($asins, $this->concurrency) as $i => $wave) {
            if ($i > 0 && $this->delayMs > 0) {
                usleep($this->delayMs * 1000);
            }
            foreach ($this->getWave($wave, $cookie) as $asin => $html) {
                $out[$asin] = $html === null
                    ? ['price' => null, 'pageList' => null, 'source' => 'Fetch failed', 'blocked' => false, 'deliveryText' => null]
                    : $this->parse($html);
            }
        }

        return $out;
    }

    /**
     * The raw pages, in the same waves and with the same pause between them
     * as fetch(). Null where the request failed or wasn't a 200.
     *
     * @param  string[]  $asins
     * @return array<string, ?string>
     */
    public function fetchHtml(array $asins, string $cookie = ''): array
    {
        $out = [];
        foreach (array_chunk($asins, $this->concurrency) as $i => $wave) {
            if ($i > 0 && $this->delayMs > 0) {
                usleep($this->delayMs * 1000);
            }
            $out += $this->getWave($wave, $cookie);
        }

        return $out;
    }

    /**
     * Sets a guest delivery location by driving Amazon's own address-change
     * endpoint (the same one the "Deliver to" widget calls), and returns the
     * resulting session+location cookies as a header string. No login or
     * headless browser needed — this endpoint accepts anonymous sessions.
     *
     * Retries up to 3 times and throws on total failure — a silently-accepted
     * failed address-change here is catastrophic, not cosmetic: the caller
     * caches whatever comes back for hours and reuses it for that province's
     * entire day of checks, so one bad response here reads on the dashboard
     * as near-universal "regional unavailability" for that whole province,
     * not a single failed request. A successful response always includes
     * `"successful":1` in the JSON body and sets a fresh `ubid-acbca` cookie;
     * a bot-checked/rate-limited one sets neither.
     */
    public function cookieForPostalCode(string $postal): string
    {
        $lastError = 'unknown failure';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            if ($attempt > 1) {
                usleep(500_000 * $attempt);
            }

            $jar = [];
            $home = $this->cookieRequest('https://www.amazon.ca/', 'GET', null, $jar);
            $jar = array_merge($jar, $home['cookies']);

            $csrf = null;
            if ($home['body'] !== null && preg_match('/CSRF_TOKEN\s*:\s*"([^"]*)"/', $home['body'], $m)) {
                $csrf = $m[1];
            }

            $body = http_build_query([
                'locationType' => 'LOCATION_INPUT',
                'zipCode' => $postal,
                'storeContext' => 'generic',
                'deviceType' => 'web',
                'pageType' => 'Detail',
                'actionSource' => 'glow',
            ]);

            $change = $this->cookieRequest(
                'https://www.amazon.ca/portal-migration/hz/glow/address-change?actionSource=glow',
                'POST',
                $body,
                $jar,
                $csrf
            );

            $confirmed = $change['body'] !== null
                && preg_match('/"successful"\s*:\s*1/', $change['body'])
                && isset($change['cookies']['ubid-acbca']);

            if ($confirmed) {
                $jar = array_merge($jar, $change['cookies']);

                return self::cookieHeader($jar);
            }

            $lastError = "attempt $attempt: address-change did not confirm (body: "
                .substr((string) $change['body'], 0, 200).')';
        }

        throw new RuntimeException("cookieForPostalCode($postal) failed after 3 attempts — $lastError");
    }

    /**
     * @param  array<string, string>  $jar
     * @return array{body: ?string, cookies: array<string, string>}
     */
    private function cookieRequest(string $url, string $method, ?string $body, array $jar, ?string $csrf = null): array
    {
        $ch = curl_init($url);
        $headers = array_filter([
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: en-CA,en;q=0.9',
            $jar !== [] ? 'Cookie: '.self::cookieHeader($jar) : null,
            $csrf !== null ? 'Anti-Csrftoken-A2z: '.$csrf : null,
            $method === 'POST' ? 'Content-Type: application/x-www-form-urlencoded' : null,
        ]);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => self::AGENTS[array_rand(self::AGENTS)],
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POST => $method === 'POST',
            CURLOPT_POSTFIELDS => $body,
        ]);

        $raw = curl_exec($ch);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if ($raw === false || ! is_string($raw)) {
            return ['body' => null, 'cookies' => []];
        }

        $rawHeaders = substr($raw, 0, $headerSize);
        $cookies = [];
        if (preg_match_all('/^Set-Cookie:\s*([^=]+)=([^;]*)/mi', $rawHeaders, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $cookies[trim($m[1])] = trim($m[2]);
            }
        }

        return ['body' => substr($raw, $headerSize), 'cookies' => $cookies];
    }

    /** @param  array<string, string>  $jar */
    private static function cookieHeader(array $jar): string
    {
        $pairs = [];
        foreach ($jar as $name => $value) {
            $pairs[] = $name.'='.$value;
        }

        return implode('; ', $pairs);
    }

    /**
     * @param  string[]  $asins
     * @return array<string, ?string>
     */
    private function getWave(array $asins, string $cookie): array
    {
        $multi = curl_multi_init();
        $handles = [];

        foreach ($asins as $asin) {
            $ch = curl_init(self::BASE.rawurlencode($asin));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_ENCODING => '',
                CURLOPT_USERAGENT => self::AGENTS[array_rand(self::AGENTS)],
                CURLOPT_HTTPHEADER => array_filter([
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language: en-CA,en;q=0.9',
                    'Upgrade-Insecure-Requests: 1',
                    'Sec-Fetch-Dest: document',
                    'Sec-Fetch-Mode: navigate',
                    'Sec-Fetch-Site: none',
                    $cookie !== '' ? 'Cookie: '.$cookie : null,
                ]),
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$asin] = $ch;
        }

        do {
            $status = curl_multi_exec($multi, $active);
            if ($active) {
                curl_multi_select($multi, 1.0);
            }
        } while ($active && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $asin => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $out[$asin] = ($body !== null && $body !== '' && $code === 200) ? $body : null;
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);

        return $out;
    }

    /** @return array{price: ?float, pageList: ?float, source: string, blocked: bool, deliveryText: ?string} */
    public function parse(string $html): array
    {
        if ($this->isBotCheck($html)) {
            return ['price' => null, 'pageList' => null, 'source' => 'Bot check', 'blocked' => true, 'deliveryText' => null];
        }

        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new DOMXPath($doc);

        $price = $this->firstMoney($xp, self::PRICE_PATHS);
        $list = $this->firstMoney($xp, self::LIST_PATHS);
        $delivery = $this->deliveryText($xp);

        if ($price === null) {
            $availability = $this->firstText($xp, ['//div[@id="availability"]']);
            $source = ($availability !== null && stripos($availability, 'unavailable') !== false)
                ? 'Unavailable'
                : 'No buy box';

            return ['price' => null, 'pageList' => $list, 'source' => $source, 'blocked' => false, 'deliveryText' => $delivery];
        }

        return [
            'price' => $price,
            'pageList' => $list,
            'source' => $this->seller($xp),
            'blocked' => false,
            'deliveryText' => $delivery,
        ];
    }

    /** The primary buy-box delivery promise, e.g. "Tomorrow, August 14" or "Monday, August 17". */
    private function deliveryText(DOMXPath $xp): ?string
    {
        $nodes = $xp->query(self::DELIVERY_PATH);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }
        $node = $nodes->item(0);
        if (! $node instanceof DOMElement) {
            return null;
        }
        $value = $node->getAttribute('data-csa-c-delivery-time');

        return $value !== '' ? $value : null;
    }

    private function seller(DOMXPath $xp): string
    {
        $raw = $this->firstText($xp, self::SELLER_PATHS);
        if ($raw === null) {
            return 'Unknown';
        }
        $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        if ($raw === '') {
            return 'Unknown';
        }
        if (preg_match('/Sold by\s*:?\s*(.+?)(?:\s+(?:and |Ships|Dispatch)|$)/iu', $raw, $m)) {
            $raw = trim($m[1]);
        }
        if (stripos($raw, 'amazon') !== false) {
            return 'Amazon.ca';
        }

        return mb_substr($raw, 0, 40);
    }

    /** @param  string[]  $paths */
    private function firstMoney(DOMXPath $xp, array $paths): ?float
    {
        foreach ($paths as $path) {
            $text = $this->firstText($xp, [$path]);
            if ($text === null) {
                continue;
            }
            // "CDN$ 24.99", "$24.99", "$1,299.00"
            if (preg_match('/([0-9][0-9,]*(?:\.[0-9]{1,2})?)/', str_replace(' ', '', $text), $m)) {
                $value = (float) str_replace(',', '', $m[1]);
                if ($value > 0) {
                    return round($value, 2);
                }
            }
        }

        return null;
    }

    /** @param  string[]  $paths */
    private function firstText(DOMXPath $xp, array $paths): ?string
    {
        foreach ($paths as $path) {
            $nodes = $xp->query($path);
            if ($nodes === false) {
                continue;
            }
            foreach ($nodes as $node) {
                $text = trim($node->textContent);
                if ($text !== '') {
                    return $text;
                }
            }
        }

        return null;
    }

    private function isBotCheck(string $html): bool
    {
        foreach ([
            'Enter the characters you see below',
            '/errors/validateCaptcha',
            'To discuss automated access to Amazon data',
            'Sorry, we just need to make sure you\'re not a robot',
            'api-services-support@amazon.com',
        ] as $needle) {
            if (stripos($html, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}
