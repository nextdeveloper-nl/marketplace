<?php

namespace NextDeveloper\Marketplace\Tests\Helpers;

use NextDeveloper\Marketplace\Helpers\MarketAccess;
use PHPUnit\Framework\TestCase;

/**
 * Which market operations fall back to the role's update policy instead of IAM's creator-only rule
 * for public rows. No database needed.
 */
class MarketAccessTest extends TestCase
{
    public function test_updating_a_public_market_uses_the_account_wide_role_policy(): void
    {
        $this->assertTrue(MarketAccess::needsAccountWideUpdate('update', true));
        $this->assertTrue(MarketAccess::needsAccountWideUpdate('save', true));
    }

    public function test_private_markets_and_other_operations_keep_the_iam_answer(): void
    {
        $this->assertFalse(MarketAccess::needsAccountWideUpdate('update', false));
        $this->assertFalse(MarketAccess::needsAccountWideUpdate('read', true));
        $this->assertFalse(MarketAccess::needsAccountWideUpdate('delete', true));
        $this->assertFalse(MarketAccess::needsAccountWideUpdate('create', true));
    }
}
