<?php

namespace App\Support;

/**
 * Formatting for the Control Centre's product cards, ported from the old
 * app's BirdseyeFormatter with this app's colour classes. A class rather
 * than functions declared in the view: a view included twice in one process
 * would declare them twice.
 */
class CardFormatter
{
    /** "vs prior 13wk": blank with no prior period (not 0%), a neutral arrow when it rounds to 0%. */
    public static function changeIndicator(?float $changePct): string
    {
        if ($changePct === null) {
            return '';
        }
        $rounded = number_format(abs($changePct), 0);
        if ((float) $rounded === 0.0) {
            return ' <span class="faint text-xs">→ 0% vs prior 13wk</span>';
        }

        return ' <span class="'.($changePct >= 0 ? 'text-good' : 'text-bad').' text-xs">'.($changePct >= 0 ? '↑' : '↓').' '.$rounded.'% vs prior 13wk</span>';
    }

    /** The same without the repeated "vs prior 13wk", for one line per province. */
    public static function changeIndicatorCompact(?float $changePct): string
    {
        if ($changePct === null) {
            return '';
        }
        $rounded = number_format(abs($changePct), 0);
        if ((float) $rounded === 0.0) {
            return '<span class="faint">→0%</span>';
        }

        return '<span class="'.($changePct >= 0 ? 'text-good' : 'text-bad').'">'.($changePct >= 0 ? '↑' : '↓').$rounded.'%</span>';
    }

    public static function money(?float $v, int $decimals = 0): string
    {
        return $v === null ? '—' : '$'.number_format($v, $decimals);
    }

    public static function pct(?float $v): string
    {
        return $v === null ? '—' : number_format($v, 1).'%';
    }
}
