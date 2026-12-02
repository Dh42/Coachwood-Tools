<?php

namespace Tests\Unit\Support;

use App\Support\CardFormatter;
use PHPUnit\Framework\TestCase;

/** Ported from the old app's BirdseyeFormatterTest, with this app's colour classes. */
class CardFormatterTest extends TestCase
{
    public function test_change_indicator_compact_blank_for_null(): void
    {
        $this->assertSame('', CardFormatter::changeIndicatorCompact(null));
    }

    public function test_change_indicator_compact_up(): void
    {
        $this->assertSame('<span class="text-good">↑12%</span>', CardFormatter::changeIndicatorCompact(12.4));
    }

    public function test_change_indicator_compact_down(): void
    {
        $this->assertSame('<span class="text-bad">↓12%</span>', CardFormatter::changeIndicatorCompact(-12.4));
    }

    public function test_change_indicator_compact_rounds_to_neutral_zero(): void
    {
        $this->assertSame('<span class="faint">→0%</span>', CardFormatter::changeIndicatorCompact(0.2));
    }

    public function test_change_indicator_compact_has_no_vs_prior_text(): void
    {
        $this->assertStringNotContainsString('vs prior', CardFormatter::changeIndicatorCompact(50.0));
    }
}
