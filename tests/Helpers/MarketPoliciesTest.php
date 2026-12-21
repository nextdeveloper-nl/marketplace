<?php

namespace NextDeveloper\Marketplace\Tests\Helpers;

use NextDeveloper\Marketplace\Helpers\MarketPolicies;
use PHPUnit\Framework\TestCase;

/**
 * leo4#1567: which version of a policy applies to a product. The HTTP side (storage, access, clearing an
 * override) is covered by tests/Feature/Marketplace/MarketPoliciesTest.php in leo4.
 */
class MarketPoliciesTest extends TestCase
{
    public function test_the_market_applies_when_the_product_has_nothing(): void
    {
        $this->assertSame(
            ['source' => 'market', 'text' => 'Market', 'document' => 'market.pdf'],
            MarketPolicies::resolve(null, null, 'Market', 'market.pdf')
        );
    }

    public function test_a_product_text_or_pdf_replaces_the_whole_market_version(): void
    {
        $this->assertSame(
            ['source' => 'product', 'text' => 'Own', 'document' => null],
            MarketPolicies::resolve('Own', null, 'Market', 'market.pdf')
        );
        $this->assertSame(
            ['source' => 'product', 'text' => null, 'document' => 'own.pdf'],
            MarketPolicies::resolve(null, 'own.pdf', 'Market', 'market.pdf')
        );
    }

    public function test_nothing_applies_when_neither_has_a_version(): void
    {
        $this->assertSame(['source' => null, 'text' => null, 'document' => null], MarketPolicies::resolve('', null, ' ', null));
    }

    /**
     * @dataProvider blankTexts
     */
    public function test_a_blank_product_text_inherits(?string $blank): void
    {
        $this->assertNull(MarketPolicies::textOrNull($blank));
        $this->assertSame('market', MarketPolicies::resolve($blank, null, 'Market', null)['source']);
    }

    public static function blankTexts(): array
    {
        return [[null], [''], [" \n\t"], ['<p><br></p>'], ['<p>&nbsp;</p>'], ["\u{200B}"]];
    }

    public function test_a_text_is_returned_exactly_as_stored(): void
    {
        foreach ([' <p>30 days</p> ', '<img src="a.png">', '0'] as $text) {
            $this->assertSame($text, MarketPolicies::textOrNull($text));
        }
    }
}
