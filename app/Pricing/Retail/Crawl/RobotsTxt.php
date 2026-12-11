<?php

namespace App\Pricing\Retail\Crawl;

/**
 * The rules a site's robots.txt gives every crawler (`User-agent: *`), read
 * the way the standard says: the longest matching Allow or Disallow path
 * wins, and Allow wins a tie. `*` matches anything and `$` ends the path.
 */
final class RobotsTxt
{
    /** @param  list<array{allow: bool, path: string}>  $rules */
    private function __construct(private readonly array $rules) {}

    public static function parse(string $body): self
    {
        $rules = [];
        $applies = false;
        $inAgents = false;

        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));
            if (! str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);

            if ($field === 'user-agent') {
                // Consecutive User-agent lines share the rules that follow.
                $applies = $inAgents ? ($applies || $value === '*') : $value === '*';
                $inAgents = true;

                continue;
            }
            $inAgents = false;

            if ($applies && in_array($field, ['allow', 'disallow'], true) && $value !== '') {
                $rules[] = ['allow' => $field === 'allow', 'path' => $value];
            }
        }

        return new self($rules);
    }

    /** A site with no robots.txt allows everything. */
    public static function allowAll(): self
    {
        return new self([]);
    }

    public function allows(string $url): bool
    {
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $best = null;

        foreach ($this->rules as $rule) {
            if (! preg_match(self::pattern($rule['path']), $path)) {
                continue;
            }
            $length = strlen($rule['path']);
            if ($best === null || $length > $best['length'] || ($length === $best['length'] && $rule['allow'])) {
                $best = ['length' => $length, 'allow' => $rule['allow']];
            }
        }

        return $best === null || $best['allow'];
    }

    private static function pattern(string $path): string
    {
        $anchored = str_ends_with($path, '$');
        $quoted = str_replace('\*', '.*', preg_quote($anchored ? substr($path, 0, -1) : $path, '~'));

        return '~^'.$quoted.($anchored ? '$' : '').'~';
    }
}
