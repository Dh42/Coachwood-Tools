<?php

namespace Tests\Unit\Services\PriceMonitor;

use App\Services\PriceMonitor\AmazonScraperProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The ported Amazon.ca parser on thirteen real saved pages (Phase 2 plan,
 * step 1; tests/Fixtures/pricing/amazon-ca/README.md). Each expected buy-box
 * price was checked against the offers API's buy-box price for the same
 * page, saved the same day.
 */
class AmazonPageParserTest extends TestCase
{
    private static function page(string $asin): string
    {
        return gzdecode(file_get_contents(base_path("tests/Fixtures/pricing/amazon-ca/{$asin}.html.gz")));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function pages(): array
    {
        $priced = fn (float $price, ?float $list, string $seller, ?float $sns, string $availability = 'In Stock', string $delivery = 'Thursday, December 3', ?string $deal = null, ?string $promo = null) => [
            'price' => $price, 'pageList' => $list, 'source' => $seller, 'blocked' => false, 'deliveryText' => $delivery,
            'status' => 'ok', 'snsPrice' => $sns, 'availabilityText' => $availability, 'dealBadge' => $deal, 'promoText' => $promo, 'couponText' => null,
        ];
        $none = fn (string $source, string $status, ?string $availability) => [
            'price' => null, 'pageList' => null, 'source' => $source, 'blocked' => false, 'deliveryText' => null,
            'status' => $status, 'snsPrice' => null, 'availabilityText' => $availability, 'dealBadge' => null, 'promoText' => null, 'couponText' => null,
        ];
        $gone = "Currently unavailable. We don't know when or if this item will be back in stock.";

        // Found issue 38: on the four Amazon.ca pages with no "Was"/"List
        // Price", the old parser read the Subscribe & Save row's "One-Time
        // Price" (the price itself) as the list price, and on B07CBRYNVY the
        // per-kilogram price. All five now have none.
        return [
            'Amazon.ca' => ['B077WQVWR5', $priced(18.02, null, 'Amazon.ca', 16.22)],
            'Amazon.ca, second' => ['B07FFFDQ3C', $priced(23.71, null, 'Amazon.ca', 21.34)],
            'Amazon.ca, with a promotion' => ['B00U0LMRNC', $priced(11.06, null, 'Amazon.ca', 10.51, promo: 'Save 5% on any 5 qualifying items')],
            'Amazon.ca, picked as discounted' => ['B0172CTFJU', $priced(63.94, null, 'Amazon.ca', 60.74)],
            'Amazon.ca, "Was" price shown' => ['B0744NCYSK', $priced(41.24, 47.99, 'Amazon.ca', 37.12)],
            'Amazon.ca, Cyber Monday deal' => ['B0853D59CM', $priced(53.99, 71.99, 'Amazon.ca', 48.59, deal: 'Cyber Monday Deal')],
            'another seller, "Was" price shown' => ['B079X289CX', $priced(9.99, 18.99, 'BioSteel', 9.99)],
            'another seller, "List Price" shown' => ['B08HZD587D', $priced(9.99, 19.99, 'BioSteel', 9.99)],
            'another seller, no list price, no Subscribe & Save' => ['B07CBRYNVY', $priced(109.9, null, 'Judith Road', null, 'Only 4 left in stock.', 'December 1 - 2')],
            'no buy box, other sellers listed' => ['B07C1D578J', $none('No buy box', 'no_offer', null)],
            // The old source said "No buy box"; the page and the offers API say nothing is buyable.
            'temporarily out of stock' => ['B00AVPI1NW', $none('No buy box', 'unavailable', 'Temporarily out of stock. We are working hard to be back in stock as soon as possible.')],
            'unavailable' => ['B0744NMF5X', $none('Unavailable', 'unavailable', $gone)],
            'unavailable, second' => ['B07BZZZQ4B', $none('Unavailable', 'unavailable', $gone)],
        ];
    }

    #[DataProvider('pages')]
    public function test_each_saved_page_parses_as_expected(string $asin, array $expected): void
    {
        $this->assertSame($expected, (new AmazonScraperProvider)->parse(self::page($asin)));
    }

    public function test_a_bot_check_page_is_blocked(): void
    {
        $parsed = (new AmazonScraperProvider)->parse('<html><body><form action="/errors/validateCaptcha">Enter the characters you see below</form></body></html>');

        $this->assertSame(['blocked', true, 'Bot check'], [$parsed['status'], $parsed['blocked'], $parsed['source']]);
    }

    /** A page with no price and no product title isn't a page the parser knows: a markup change must not read as "no offer". */
    public function test_a_page_without_a_product_title_or_price_is_a_parse_failure(): void
    {
        $parsed = (new AmazonScraperProvider)->parse('<html><body><div id="something-new">Made-up redesigned page</div></body></html>');

        $this->assertSame('parse_failed', $parsed['status']);
        $this->assertSame('No buy box', $parsed['source'], 'the old source is unchanged');
    }

    /** A sanity check on the fixtures themselves: the buy-box price matches the offers API's. */
    #[DataProvider('pages')]
    public function test_the_parsed_price_matches_the_offers_apis_buy_box_price(string $asin, array $expected): void
    {
        $offers = json_decode(file_get_contents(base_path("tests/Fixtures/pricing/amazon-ca/{$asin}.offers.json")), true);
        $winner = collect($offers['body']['payload']['Offers'] ?? [])->firstWhere('IsBuyBoxWinner', true);

        $this->assertSame($expected['price'], $winner === null ? null : (float) $winner['ListingPrice']['Amount']);
    }
}
