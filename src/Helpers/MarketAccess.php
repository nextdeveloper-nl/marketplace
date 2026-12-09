<?php

namespace NextDeveloper\Marketplace\Helpers;

use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Database\Models\Markets;

/**
 * Who may read or change a market from the panel's market screens (website connection, moving products).
 *
 * The market must belong to the current account and the user's marketplace role must allow the operation.
 * IAM refuses `update` on any `is_public` row for everyone but the user who created it; a public market
 * still belongs to the whole account, so for public markets the role's own update policy decides instead
 * (operation granted + same account), without the creator-only rule.
 */
final class MarketAccess
{
    public static function allows(Markets $market, string $operation): bool
    {
        $account = UserHelper::currentAccount();

        if (! $account || (int) $market->iam_account_id !== (int) $account->id) {
            return false;
        }

        if (UserHelper::can($operation, $market)) {
            return true;
        }

        if (! self::needsAccountWideUpdate($operation, (bool) $market->is_public)) {
            return false;
        }

        $user = UserHelper::me();
        $role = $user ? UserHelper::getRoleForModel($market, $user) : null;

        if (! $role) {
            return false;
        }

        return (bool) app($role->class)->checkUpdatePolicy($market, $user);
    }

    /**
     * Only an `update` of a public market falls back to the role's update policy.
     */
    public static function needsAccountWideUpdate(string $operation, bool $isPublic): bool
    {
        return $isPublic && in_array($operation, ['update', 'save'], true);
    }
}
