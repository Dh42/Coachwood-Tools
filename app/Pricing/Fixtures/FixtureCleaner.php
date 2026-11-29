<?php

namespace App\Pricing\Fixtures;

/**
 * Makes a saved Amazon.ca product page safe to commit as a test fixture
 * (Phase 2 plan, step 1; decision 2026-11-29). The page is public, but it
 * carries the session it was fetched in: session IDs, CSRF tokens and the
 * like, in scripts, hidden inputs and attributes.
 *
 * Every script and style block goes, since nothing the parser reads is in
 * them. Then every value named like a session, token, CSRF, `ubid`, `sid`
 * or `clientId` is emptied, wherever it sits: an attribute, a hidden input,
 * a meta tag, a key in JSON kept in an attribute (`&quot;`-escaped or
 * plain), or a URL query parameter. Session IDs in link paths are zeroed,
 * and so are IP addresses.
 *
 * The first real pages (2026-11-29) showed what the first version missed:
 * `data-sid`, CSRF tokens in JSON and meta tags, the session ID in links,
 * and the server's IP address in an `ipAddress` key. The raw page stays on
 * the server; the cleaned copy is still read by a person before it's
 * committed.
 */
final class FixtureCleaner
{
    private const SECRET_NAME = '(?:[\w:.-]*(?:csrf|token|session|ubid|clientid)[\w:.-]*|(?:[\w:.]*[-_:.])?sid)';

    public static function clean(string $html): string
    {
        $html = preg_replace('#<script\b[^>]*>.*?</script\s*>#is', '', $html) ?? $html;
        $html = preg_replace('#<style\b[^>]*>.*?</style\s*>#is', '', $html) ?? $html;
        $html = preg_replace('#<noscript\b[^>]*>.*?</noscript\s*>#is', '', $html) ?? $html;

        // <input name="session-id" value="..."> and <meta name='...-csrf-token' content='...'>, in either attribute order.
        $html = preg_replace_callback('#<(?:input|meta)\b[^>]*>#i', function (array $m): string {
            if (! preg_match('#\b(?:name|id)\s*=\s*["\']'.self::SECRET_NAME.'["\']#i', $m[0])) {
                return $m[0];
            }

            return preg_replace('#(\b(?:value|content)\s*=\s*)(["\'])[^"\']*\2#i', '$1$2$2', $m[0]) ?? $m[0];
        }, $html) ?? $html;

        // data-csrf="...", data-session-id="...", anti-csrftoken-a2z="..."
        $html = preg_replace('#(\s'.self::SECRET_NAME.'\s*=\s*)(["\'])[^"\']*\2#i', '$1$2$2', $html) ?? $html;

        // "lazyWidgetCsrfToken":"..." and its &quot;-escaped form inside an attribute.
        $html = preg_replace('#("'.self::SECRET_NAME.'"\s*:\s*")[^"]*(")#i', '$1$2', $html) ?? $html;
        $html = preg_replace('#(&quot;'.self::SECRET_NAME.'&quot;\s*:\s*&quot;).*?(&quot;)#i', '$1$2', $html) ?? $html;

        // ?session-id=...&amp;sid=...
        $html = preg_replace('#((?:[?&]|&amp;)'.self::SECRET_NAME.'=)[^&"\'\s<>]*#i', '$1', $html) ?? $html;

        // The session ID also rides in link paths (/ref=pd_sbs_1/123-1234567-1234567?...).
        // Anything in Amazon's session-ID shape is zeroed.
        $html = preg_replace('#\b\d{3}-\d{7}-\d{7}\b#', '000-0000000-0000000', $html) ?? $html;

        // The page echoes the requesting IP address (the server's). Version
        // numbers such as Chrome/124.0.0.0 follow a slash and are kept.
        $html = preg_replace('#(?<![\w./])(?:\d{1,3}\.){3}\d{1,3}(?![\w.])#', '0.0.0.0', $html) ?? $html;

        return $html;
    }

    /** Pretty JSON with nothing removed: an offers response holds no session. */
    public static function json(array $body): string
    {
        return json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }
}
