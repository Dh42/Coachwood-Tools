<?php

namespace Tests\Unit\Services\PriceMonitor;

use App\Services\PriceMonitor\AmazonScraperProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The ported Amazon.ca parser on twelve real saved pages (Phase 2 plan,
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

    /** @return array<string, array{string, array{price: ?float, pageList: ?float, source: string, blocked: bool, deliveryText: ?string}}> */
    public static function pages(): array
    {
        $priced = fn (float $price, ?float $list, string $seller, string $delivery = 'Thursday, December 3') => [
            'price' => $price, 'pageList' => $list, 'source' => $seller, 'blocked' => false, 'deliveryText' => $delivery,
        ];
        $none = fn (string $why) => ['price' => null, 'pageList' => null, 'source' => $why, 'blocked' => false, 'deliveryText' => null];

        return [
            'Amazon.ca' => ['B077WQVWR5', $priced(18.02, 18.02, 'Amazon.ca')],
            'Amazon.ca, second' => ['B07FFFDQ3C', $priced(23.71, 23.71, 'Amazon.ca')],
            'Amazon.ca, picked as discounted' => ['B00U0LMRNC', $priced(11.06, 11.06, 'Amazon.ca')],
            'Amazon.ca, picked as discounted, second' => ['B0172CTFJU', $priced(63.94, 63.94, 'Amazon.ca')],
            'Amazon.ca, list price shown above the price' => ['B0744NCYSK', $priced(41.24, 47.99, 'Amazon.ca')],
            'another seller, list price shown' => ['B079X289CX', $priced(9.99, 18.99, 'BioSteel')],
            'another seller, list price shown, second' => ['B08HZD587D', $priced(9.99, 19.99, 'BioSteel')],
            // Found issue 38: no list price on the page, and the old parser
            // read the per-kilogram price ($134.68 / kg) as the list price.
            'another seller, no list price on the page' => ['B07CBRYNVY', $priced(109.9, null, 'Judith Road', 'December 1 - 2')],
            'no buy box' => ['B00AVPI1NW', $none('No buy box')],
            'no buy box, other sellers listed' => ['B07C1D578J', $none('No buy box')],
            'unavailable' => ['B0744NMF5X', $none('Unavailable')],
            'unavailable, second' => ['B07BZZZQ4B', $none('Unavailable')],
        ];
    }

    #[DataProvider('pages')]
    public function test_each_saved_page_parses_as_expected(string $asin, array $expected): void
    {
        $this->assertSame($expected, (new AmazonScraperProvider)->parse(self::page($asin)));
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
