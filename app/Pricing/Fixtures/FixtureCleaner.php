<?php

namespace App\Pricing\Fixtures;

/**
 * Makes a saved Amazon.ca product page safe to commit as a test fixture
 * (Phase 2 plan, step 1; decision 2026-11-29). The page is public, but it
 * carries the session it was fetched in: session IDs, CSRF tokens and the
 * like, in scripts, hidden inputs and attributes.
 *
 * Every script and style block goes, since nothing the parser reads is in
 * them. Then any attribute or hidden input whose name mentions a session,
 * token, CSRF or `ubid` has its value emptied. The raw page stays on the
 * server; the cleaned copy is still read by a person before it's committed.
 */
final class FixtureCleaner
{
    private const SECRET_NAME = '[\w:.-]*(?:csrf|token|session|ubid)[\w:.-]*';

    public static function clean(string $html): string
    {
        $html = preg_replace('#<script\b[^>]*>.*?</script\s*>#is', '', $html) ?? $html;
        $html = preg_replace('#<style\b[^>]*>.*?</style\s*>#is', '', $html) ?? $html;
        $html = preg_replace('#<noscript\b[^>]*>.*?</noscript\s*>#is', '', $html) ?? $html;

        // <input name="session-id" value="...">, in either attribute order.
        $html = preg_replace_callback('#<input\b[^>]*>#i', function (array $m): string {
            if (! preg_match('#\b(?:name|id)\s*=\s*["\']'.self::SECRET_NAME.'["\']#i', $m[0])) {
                return $m[0];
            }

            return preg_replace('#(\bvalue\s*=\s*)(["\'])[^"\']*\2#i', '$1$2$2', $m[0]) ?? $m[0];
        }, $html) ?? $html;

        // data-csrf="...", data-session-id="...", anti-csrftoken-a2z="..."
        $html = preg_replace('#(\s'.self::SECRET_NAME.'\s*=\s*)(["\'])[^"\']*\2#i', '$1$2$2', $html) ?? $html;

        return $html;
    }

    /** Pretty JSON with nothing removed: an offers response holds no session. */
    public static function json(array $body): string
    {
        return json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }
}
