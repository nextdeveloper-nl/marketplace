<?php

namespace NextDeveloper\Marketplace\Tests\Helpers;

use NextDeveloper\Marketplace\Helpers\MarketWebsite;
use NextDeveloper\Marketplace\Helpers\StockLedger;
use PHPUnit\Framework\TestCase;

/**
 * Rules of a market's website connection (leo4#1480). No database needed.
 */
class MarketWebsiteTest extends TestCase
{
    public function test_generated_keys_are_well_formed_and_unique(): void
    {
        $first = MarketWebsite::generateKey();
        $second = MarketWebsite::generateKey();

        $this->assertTrue(MarketWebsite::isWellFormedKey($first));
        $this->assertTrue(MarketWebsite::isWellFormedKey($second));
        $this->assertNotSame($first, $second);
        $this->assertSame(strlen(MarketWebsite::KEY_PREFIX) + MarketWebsite::KEY_LENGTH, strlen($first));
    }

    public function test_market_ids_and_junk_are_not_keys(): void
    {
        $this->assertFalse(MarketWebsite::isWellFormedKey('3f6c2a4e-8f1b-4c55-9d2e-0a1b2c3d4e5f'));
        $this->assertFalse(MarketWebsite::isWellFormedKey('42'));
        $this->assertFalse(MarketWebsite::isWellFormedKey(null));
        $this->assertFalse(MarketWebsite::isWellFormedKey(['mw_x']));
        $this->assertFalse(MarketWebsite::isWellFormedKey('mw_'.str_repeat('a', 39)));
        $this->assertFalse(MarketWebsite::isWellFormedKey('mw_'.str_repeat('a', 39).'%'));
        $this->assertFalse(MarketWebsite::isWellFormedKey('mw_'.str_repeat('a', 40)."\n"));
    }

    public function test_origin_of_keeps_scheme_host_and_port_only(): void
    {
        $this->assertSame('https://shop.example.com', MarketWebsite::originOf('https://Shop.Example.com/products?x=1'));
        $this->assertSame('http://localhost:3000', MarketWebsite::originOf('http://localhost:3000/'));
        $this->assertNull(MarketWebsite::originOf('javascript:alert(1)'));
        $this->assertNull(MarketWebsite::originOf('ftp://example.com'));
        $this->assertNull(MarketWebsite::originOf('example.com'));
        $this->assertNull(MarketWebsite::originOf('https://user:pass@example.com'));
        $this->assertNull(MarketWebsite::originOf(''));
        $this->assertNull(MarketWebsite::originOf(null));
    }

    public function test_allowed_origins_add_the_www_twin_and_extras(): void
    {
        $this->assertSame(
            ['https://shop.example.com', 'https://www.shop.example.com', 'https://staging.example.com', 'https://www.staging.example.com'],
            MarketWebsite::allowedOrigins('https://shop.example.com/', ['https://staging.example.com', 'not a url'])
        );

        $this->assertSame(
            ['https://www.example.com', 'https://example.com'],
            MarketWebsite::allowedOrigins('https://www.example.com', null)
        );

        $this->assertSame([], MarketWebsite::allowedOrigins(null, null));
    }

    public function test_browsers_on_other_sites_are_refused(): void
    {
        $allowed = MarketWebsite::allowedOrigins('https://shop.example.com', []);

        $this->assertTrue(MarketWebsite::allowsOrigin($allowed, 'https://shop.example.com'));
        $this->assertTrue(MarketWebsite::allowsOrigin($allowed, 'https://www.shop.example.com'));
        $this->assertFalse(MarketWebsite::allowsOrigin($allowed, 'https://evil.example.com'));
        $this->assertFalse(MarketWebsite::allowsOrigin($allowed, 'https://shop.example.com.evil.com'));
        $this->assertFalse(MarketWebsite::allowsOrigin($allowed, 'http://shop.example.com'));
        $this->assertFalse(MarketWebsite::allowsOrigin($allowed, 'null'));
        $this->assertFalse(MarketWebsite::allowsOrigin([], 'https://shop.example.com'));
    }

    public function test_requests_without_origin_are_scoped_by_the_key_alone(): void
    {
        $this->assertTrue(MarketWebsite::allowsOrigin(['https://shop.example.com'], null));
        $this->assertTrue(MarketWebsite::allowsOrigin(['https://shop.example.com'], ''));
    }

    public function test_page_size_is_bounded(): void
    {
        $this->assertSame(MarketWebsite::DEFAULT_PER_PAGE, MarketWebsite::perPage(null));
        $this->assertSame(MarketWebsite::DEFAULT_PER_PAGE, MarketWebsite::perPage('abc'));
        $this->assertSame(1, MarketWebsite::perPage('0'));
        $this->assertSame(10, MarketWebsite::perPage('10'));
        $this->assertSame(MarketWebsite::MAX_PER_PAGE, MarketWebsite::perPage(100000));
    }

    public function test_counted_stock_is_shown_as_a_quantity(): void
    {
        $plan = MarketWebsite::planPayload($this->plan(['quantity_in_inventory' => 7, 'stock_status' => 'in_stock', 'price' => '19.9']));

        $this->assertSame(7, $plan['quantity']);
        $this->assertTrue($plan['in_stock']);
        $this->assertSame('19.90', $plan['price']);
        $this->assertSame('EUR', $plan['currency']);
    }

    public function test_unlimited_and_uncounted_stock_have_no_quantity(): void
    {
        $unlimited = MarketWebsite::planPayload($this->plan(['quantity_in_inventory' => StockLedger::UNLIMITED, 'stock_status' => null]));
        $uncounted = MarketWebsite::planPayload($this->plan(['quantity_in_inventory' => null, 'stock_status' => null]));

        $this->assertNull($unlimited['quantity']);
        $this->assertTrue($unlimited['in_stock']);
        $this->assertSame('in_stock', $unlimited['stock_status']);
        $this->assertNull($uncounted['quantity']);
        $this->assertTrue($uncounted['in_stock']);
    }

    public function test_sold_out_or_waiting_plans_are_not_in_stock(): void
    {
        $empty = MarketWebsite::planPayload($this->plan(['quantity_in_inventory' => 0, 'stock_status' => null]));
        $waiting = MarketWebsite::planPayload($this->plan(['quantity_in_inventory' => 0, 'stock_status' => 'in_transit']));
        $stale = MarketWebsite::planPayload($this->plan(['quantity_in_inventory' => 0, 'stock_status' => 'in_stock']));

        $this->assertSame('out_of_stock', $empty['stock_status']);
        $this->assertFalse($empty['in_stock']);
        $this->assertSame('in_transit', $waiting['stock_status']);
        $this->assertFalse($waiting['in_stock']);
        $this->assertFalse($stale['in_stock']);
        $this->assertSame(0, $stale['quantity']);
    }

    public function test_specifications_are_sent_as_groups_and_empty_is_null(): void
    {
        $stored = [
            ['title' => null, 'items' => [['label' => 'Height', 'value' => '173', 'unit' => 'cm'], ['label' => 'Degrees of freedom', 'value' => '31', 'unit' => null]]],
            ['title' => 'Manufacturer specifications', 'items' => [['label' => 'Battery', 'value' => '1152 Wh', 'unit' => null]]],
        ];

        $this->assertSame($stored, MarketWebsite::planPayload($this->plan(['specifications' => $stored]))['specifications']);
        $this->assertNull(MarketWebsite::planPayload($this->plan(['specifications' => [['title' => 'Empty', 'items' => []]]]))['specifications']);
        $this->assertNull(MarketWebsite::planPayload($this->plan(['specifications' => null]))['specifications']);
        $this->assertNull(MarketWebsite::planPayload($this->plan([]))['specifications']);
    }

    public function test_missing_or_bad_price_is_null(): void
    {
        $this->assertNull(MarketWebsite::planPayload($this->plan(['price' => null]))['price']);
        $this->assertNull(MarketWebsite::planPayload($this->plan(['price' => 'free']))['price']);
    }

    public function test_starting_price_is_the_lowest_priced_plan(): void
    {
        $this->assertSame(
            ['amount' => '5.00', 'currency' => 'USD'],
            MarketWebsite::startingPrice([
                ['price' => null, 'currency' => 'EUR'],
                ['price' => '12.00', 'currency' => 'EUR'],
                ['price' => '5.00', 'currency' => 'USD'],
            ])
        );

        $this->assertNull(MarketWebsite::startingPrice([['price' => null, 'currency' => 'EUR']]));
        $this->assertNull(MarketWebsite::startingPrice([]));
    }

    public function test_product_link_uses_the_template_or_the_website(): void
    {
        $this->assertSame(
            'https://shop.example.com/p/red%20chair',
            MarketWebsite::productLink('https://shop.example.com', 'https://shop.example.com/p/{slug}', 'red chair', 'uuid-1')
        );
        $this->assertSame(
            'https://shop.example.com/?id=uuid-1',
            MarketWebsite::productLink('https://shop.example.com', 'https://shop.example.com/?id={id}', 'red-chair', 'uuid-1')
        );
        $this->assertSame('https://shop.example.com', MarketWebsite::productLink('https://shop.example.com', null, 'x', 'uuid-1'));
        $this->assertSame('https://shop.example.com', MarketWebsite::productLink('https://shop.example.com', 'https://shop.example.com/p', 'x', 'uuid-1'));
    }

    public function test_product_without_slug_links_by_id(): void
    {
        $this->assertSame(
            'https://shop.example.com/p/uuid-1',
            MarketWebsite::productLink('https://shop.example.com', 'https://shop.example.com/p/{slug}', null, 'uuid-1')
        );
        $this->assertSame(
            'https://shop.example.com/p/uuid-1',
            MarketWebsite::productLink('https://shop.example.com', 'https://shop.example.com/p/{slug}', '', 'uuid-1')
        );
    }

    public function test_product_url_template_needs_an_address_and_slug(): void
    {
        $this->assertTrue(MarketWebsite::isValidProductUrlTemplate('https://shop.example.com/products/{slug}'));
        $this->assertTrue(MarketWebsite::isValidProductUrlTemplate('https://shop.example.com/?product={slug}'));
        $this->assertTrue(MarketWebsite::isValidProductUrlTemplate('https://shop.example.com/item/{id}'));
        $this->assertFalse(MarketWebsite::isValidProductUrlTemplate('https://shop.example.com/products'));
        $this->assertFalse(MarketWebsite::isValidProductUrlTemplate('javascript:{slug}'));
        $this->assertFalse(MarketWebsite::isValidProductUrlTemplate(null));
        $this->assertFalse(MarketWebsite::isValidProductUrlTemplate('https://shop.comhttps://www.shop.com/products/{slug}'));
        $this->assertFalse(MarketWebsite::isValidProductUrlTemplate('https://shop/products/{slug}'));
        $this->assertFalse(MarketWebsite::isValidProductUrlTemplate('https://shop.example.com/products/ {slug}'));
    }

    public function test_website_address_is_only_scheme_host_and_port(): void
    {
        $this->assertTrue(MarketWebsite::isWebsiteAddress('https://www.plusclouds.com'));
        $this->assertTrue(MarketWebsite::isWebsiteAddress(' https://Shop.Example.com/ '));
        $this->assertTrue(MarketWebsite::isWebsiteAddress('https://shop.example.com.tr'));
        $this->assertTrue(MarketWebsite::isWebsiteAddress('http://localhost:3000'));
        $this->assertTrue(MarketWebsite::isWebsiteAddress('http://127.0.0.1:8080/'));
        $this->assertTrue(MarketWebsite::isWebsiteAddress('https://xn--bcher-kva.example'));

        // two addresses glued together (prefilled field + typed address)
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://plusclouds.comhttps://www.plusclouds.com'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://plusclouds.com https://www.plusclouds.com'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://shop.example.com/store'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://shop.example.com/?ref=1'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://shop.example.com#top'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://shop'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://shop.123'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://-shop.example.com'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://shop_example.com'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('shop.example.com'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('ftp://shop.example.com'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress('https://user:pass@shop.example.com'));
        $this->assertFalse(MarketWebsite::isWebsiteAddress(''));
        $this->assertFalse(MarketWebsite::isWebsiteAddress(null));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{uuid: string, name: ?string, sku: ?string, price: mixed, currency: ?string, offering_type: ?string, billing_period: ?string, stock_status: ?string, quantity_in_inventory: ?int, expected_arrival_at: ?string}
     */
    private function plan(array $overrides): array
    {
        return array_merge([
            'uuid' => 'plan-uuid',
            'name' => 'Standard',
            'sku' => 'SKU-1',
            'price' => '10',
            'currency' => 'EUR',
            'offering_type' => 'sale',
            'billing_period' => 'one_time',
            'stock_status' => 'in_stock',
            'quantity_in_inventory' => 5,
            'expected_arrival_at' => null,
        ], $overrides);
    }
}
