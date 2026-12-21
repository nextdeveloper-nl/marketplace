<?php

namespace NextDeveloper\Marketplace\Helpers;

use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Authorization\Roles\MarketplaceAdminRole;
use NextDeveloper\Marketplace\Database\Models\Products;

/**
 * Who may read the documents and policies of a product that Products' AuthorizationScope let through.
 *
 * The scope alone is too wide for files: it shows a marketplace user every active product of a public market, also
 * those whose own `is_public` is off. A product that is not public is for its own account (and platform staff) only.
 */
final class ProductAccess
{
    public static function canRead(Products $product): bool
    {
        return (bool) $product->is_public
            || self::owns($product)
            || UserHelper::hasRole('system-admin')
            || UserHelper::hasRole(MarketplaceAdminRole::NAME);
    }

    /**
     * Whether the product belongs to the account the user is working in.
     */
    public static function owns(Products $product): bool
    {
        $account = UserHelper::currentAccount();

        return $account !== null && (int) $product->iam_account_id === (int) $account->id;
    }
}
