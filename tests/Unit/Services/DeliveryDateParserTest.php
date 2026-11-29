<?php

namespace Tests\Unit\Services;

use App\Services\PriceMonitor\DeliveryDateParser;
use DateTimeImmutable;
use Tests\TestCase;

class DeliveryDateParserTest extends TestCase
{
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        // A fixed Thursday so weekday-diff and month/day resolution are deterministic.
        $this->now = new DateTimeImmutable('2026-08-13 09:00:00');
    }

    public function test_null_and_empty_text_return_null(): void
    {
        $this->assertNull(DeliveryDateParser::parse(null, $this->now));
        $this->assertNull(DeliveryDateParser::parse('', $this->now));
    }

    public function test_today_and_tomorrow(): void
    {
        $this->assertSame(0, DeliveryDateParser::parse('Today', $this->now));
        $this->assertSame(1, DeliveryDateParser::parse('Tomorrow, August 14', $this->now));
    }

    public function test_full_month_name(): void
    {
        $this->assertSame(4, DeliveryDateParser::parse('Monday, August 17', $this->now));
    }

    public function test_abbreviated_month_name(): void
    {
        // Regression: abbreviated months ("Sep") must resolve via prefix match,
        // not just exact full-name comparison.
        $this->assertSame(33, DeliveryDateParser::parse('Sep 15', $this->now));
    }

    public function test_date_range_uses_the_later_date_and_correct_separator(): void
    {
        // Regression: the separator between the two month/day pairs must be
        // [^a-z0-9]+, not \D+ — \D+ also matches letters and eats into the
        // second month name, leaving too little for it to match at all.
        $this->assertSame(33, DeliveryDateParser::parse('Aug 28 - Sep 15', $this->now));
    }

    public function test_bare_weekday_means_the_upcoming_one_not_today(): void
    {
        // $this->now is a Thursday — asking for "Thursday" alone should mean
        // next Thursday (7 days out), not today.
        $this->assertSame(7, DeliveryDateParser::parse('Thursday', $this->now));
        $this->assertSame(3, DeliveryDateParser::parse('Sunday', $this->now));
    }

    public function test_unparseable_text_returns_null(): void
    {
        $this->assertNull(DeliveryDateParser::parse('Currently unavailable', $this->now));
    }
}
