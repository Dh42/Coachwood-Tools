<?php

namespace App\Services\PriceMonitor;

use DateTimeImmutable;

/**
 * Ports the legacy tool's delivery-text parser verbatim, including its two
 * already-fixed bugs (preserved, not reintroduced): abbreviated month names
 * ("Aug", "Sept") are matched via a prefix check, not just full names; and
 * the date-range separator is `[^a-z0-9]+`, not `\D+` — `\D+` also matches
 * letters, so it greedily eats into the second month name and leaves too
 * little for that group to match.
 */
final class DeliveryDateParser
{
    private const MONTHS = [
        'january', 'february', 'march', 'april', 'may', 'june', 'july',
        'august', 'september', 'october', 'november', 'december',
    ];

    private const WEEKDAYS = [
        'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday',
    ];

    /**
     * Returns whole days from "now" to the estimate, or null if unparseable.
     */
    public static function parse(?string $text, ?DateTimeImmutable $now = null): ?int
    {
        if ($text === null || $text === '') {
            return null;
        }
        $now = $now ?? new DateTimeImmutable('now');
        $today = $now->setTime(0, 0, 0);
        $t = strtolower(trim($text));

        if (str_starts_with($t, 'today')) {
            return 0;
        }
        if (str_starts_with($t, 'tomorrow')) {
            return 1;
        }

        $monthIndex = function (string $token): ?int {
            if (strlen($token) < 3) {
                return null;
            }
            foreach (self::MONTHS as $i => $full) {
                if (str_starts_with($full, $token)) {
                    return $i;
                }
            }

            return null;
        };

        $resolveMonthDay = function (int $mi, string $day) use ($today): DateTimeImmutable {
            $candidate = $today->setDate((int) $today->format('Y'), $mi + 1, (int) $day);
            if ($candidate < $today->modify('-30 days')) {
                $candidate = $candidate->modify('+1 year');
            }

            return $candidate;
        };

        // Range "Aug 28 - Sep 15" / "August 28 - September 15" — use the later date.
        if (preg_match('/([a-z]+)\.?\s+(\d{1,2})[^a-z0-9]+([a-z]+)\.?\s+(\d{1,2})/', $t, $m)) {
            $mi = $monthIndex($m[3]);
            if ($mi !== null) {
                $date = $resolveMonthDay($mi, $m[4]);

                return (int) $today->diff($date)->format('%r%a');
            }
        }

        if (preg_match('/([a-z]+)\.?\s+(\d{1,2})/', $t, $m)) {
            $mi = $monthIndex($m[1]);
            if ($mi !== null) {
                $date = $resolveMonthDay($mi, $m[2]);

                return (int) $today->diff($date)->format('%r%a');
            }
        }

        foreach (self::WEEKDAYS as $wi => $weekday) {
            if (str_contains($t, $weekday)) {
                $diff = ($wi - (int) $today->format('w') + 7) % 7;

                return $diff === 0 ? 7 : $diff; // a bare weekday name means the upcoming one, not today
            }
        }

        return null;
    }
}
