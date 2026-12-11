<?php

namespace App\Pricing\Retail\Crawl;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Reads a retailer's public pages for the price crawlers (decision
 * 2026-12-10), as a polite, honest reader:
 *
 * - it says what it is (pricing.crawl.user_agent) and never poses as a browser
 * - it reads each site's robots.txt first and skips what that disallows
 * - it pauses between requests (pricing.crawl.pause_ms) and stops at a
 *   ceiling of pages per run (pricing.crawl.max_pages)
 * - a refusal (401, 403, 429, or a bot-check page) ends that retailer's run
 *   as RetailerBlocked. There is no retry past it, no cookies, no sign-in.
 */
final class PageFetcher
{
    /** Text only a bot-check page carries. Checked on refusals and on short pages. */
    private const BOT_CHECKS = ['captcha-delivery.com', 'Just a moment...', 'px-captcha', 'Pardon Our Interruption', '_Incapsula_Resource', 'Access Denied'];

    /** @var array<string, RobotsTxt> */
    private array $robots = [];

    private int $pages = 0;

    private bool $paused = false;

    /** The page's body. A page that isn't there is an error; see find(). */
    public function get(string $url): string
    {
        return $this->find($url) ?? throw new RuntimeException("{$url} was not found (HTTP 404).");
    }

    /** The page's body, or null when the site says it's gone (404 or 410). */
    public function find(string $url): ?string
    {
        if (! $this->robotsFor($url)->allows($url)) {
            throw new RetailerBlocked("The site's robots.txt disallows {$url}.");
        }

        return $this->request($url);
    }

    public function pagesRead(): int
    {
        return $this->pages;
    }

    private function robotsFor(string $url): RobotsTxt
    {
        $origin = parse_url($url, PHP_URL_SCHEME).'://'.parse_url($url, PHP_URL_HOST);

        if (! isset($this->robots[$origin])) {
            $body = $this->request($origin.'/robots.txt');
            $this->robots[$origin] = $body === null ? RobotsTxt::allowAll() : RobotsTxt::parse($body);
        }

        return $this->robots[$origin];
    }

    private function request(string $url): ?string
    {
        if ($this->pages >= (int) config('pricing.crawl.max_pages')) {
            throw new RuntimeException('Stopped at the ceiling of '.config('pricing.crawl.max_pages').' pages for one run (pricing.crawl.max_pages).');
        }
        if ($this->paused) {
            Sleep::for((int) config('pricing.crawl.pause_ms'))->milliseconds();
        }
        $this->paused = true;
        $this->pages++;

        $response = Http::withHeaders(['User-Agent' => (string) config('pricing.crawl.user_agent'), 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language' => 'en-CA,en;q=0.9'])
            ->timeout((int) config('pricing.crawl.timeout_seconds'))
            ->get($url);
        $status = $response->status();
        $body = $response->body();

        if (in_array($status, [404, 410], true) && ! $this->isBotCheck($body)) {
            return null;
        }
        if (in_array($status, [401, 403, 429], true) || (($status >= 400 || strlen($body) < 20000) && $this->isBotCheck($body))) {
            throw new RetailerBlocked("The site refused an automated reader (HTTP {$status}) at {$url}.");
        }
        if ($status !== 200) {
            throw new RuntimeException("HTTP {$status} from {$url}.");
        }

        return $body;
    }

    private function isBotCheck(string $body): bool
    {
        foreach (self::BOT_CHECKS as $marker) {
            if (str_contains($body, $marker)) {
                return true;
            }
        }

        return false;
    }
}
