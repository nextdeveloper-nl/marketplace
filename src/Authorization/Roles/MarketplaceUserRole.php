<?php

namespace NextDeveloper\Marketplace\Authorization\Roles;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\CRM\Database\Models\AccountManagers;
use NextDeveloper\IAM\Authorization\Roles\AbstractRole;
use NextDeveloper\IAM\Authorization\Roles\IAuthorizationRole;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Helpers\ProductVisibility;

class MarketplaceUserRole extends AbstractRole implements IAuthorizationRole
{
    public const NAME = 'marketplace-user';

    public const LEVEL = 150;

    public const DESCRIPTION = 'Marketplace user can see and subscribe to marketplace items.';

    public const DB_PREFIX = 'marketplace';

    /**
     * Applies basic member role sql for Eloquent
     *
     * @param Builder $builder
     * @param Model $model
     * @return void
     */
    public function apply(Builder $builder, Model $model)
    {
        //  Own products, plus the public ones of public markets
        if($model->getTable() == 'marketplace_products' || $model->getTable() == 'marketplace_products_perspective') {
            //  Products are account-owned: every user in the account must see the products created by
            //  their colleagues or by automated processes. So we only filter by account, not by user
            //  (same as the catalogs/markets scopes and MarketplaceSuccessManagerRole).
            $builder->where('iam_account_id', UserHelper::currentAccount()->id);

            ProductVisibility::orPublicProducts($builder);

            return;
        }

        if($model->getTable() == 'marketplace_markets' || $model->getTable() == 'marketplace_markets_perspective') {
            $builder->where([
                'is_public' => true,
                'is_active' => true
            ])->orWhere([
                'iam_account_id' => UserHelper::currentAccount()->id,
            ]);

            return;
        }

        if($model->getTable() == 'marketplace_product_catalogs' || $model->getTable() == 'marketplace_product_catalogs_perspective') {
            $builder->where('iam_account_id', UserHelper::currentAccount()->id);

            ProductVisibility::orPublicPlans($builder);

            return;
        }

        // Added: the mapping tables have no iam_account_id of their own. A user sees the mappings of the
        // products (and catalog entries) of their own account, which is what the panel needs to decide
        // between "Link to eBay" and "Sync with eBay" for a product.
        // Without LimitScope, which would cap the subquery at 20 products and hide the links of the others.
        if($model->getTable() == 'marketplace_product_mappings') {
            $builder->whereIn(
                'marketplace_product_id',
                Products::withoutGlobalScopes([AuthorizationScope::class, LimitScope::class])
                    ->where('iam_account_id', UserHelper::currentAccount()->id)
                    ->select('id')
            );

            return;
        }

        if($model->getTable() == 'marketplace_product_catalog_mappings') {
            $builder->whereIn(
                'marketplace_product_catalog_id',
                ProductCatalogs::withoutGlobalScopes([AuthorizationScope::class, LimitScope::class])
                    ->where('iam_account_id', UserHelper::currentAccount()->id)
                    ->select('id')
            );

            return;
        }

        $builder->where('iam_account_id', '=', UserHelper::currentAccount()->id);
    }

    public function getModule()
    {
        return 'marketplace';
    }

    public function allowedOperations() :array
    {
        return [
            // leo4#1586: the shared industries list, for the product industries picker (no CRM role needed).
            'crm_industries:read',
            'marketplace_markets_perspective:read',
            'marketplace_order_items_perspective:read',
            'marketplace_product_catalogs_perspective:read',
            'marketplace_products_perspective:read',

            'marketplace_markets:read',
            'marketplace_markets:create',
            'marketplace_products:read',
            'marketplace_product_catalogs:read',
            // Product families (leo4#1397).
            'marketplace_product_relations:read',
            'marketplace_subscriptions:read',
            'marketplace_subscriptions:update',
            'marketplace_subscriptions:create',
            'marketplace_providers:read',
            // Added: the panel lists provider sync states next to providers (was 403 for normal users).
            'marketplace_provider_sync_states:read',
            // Added: read-only. Mappings are written by the sync and link services, never by users.
            'marketplace_product_mappings:read',
            'marketplace_product_catalog_mappings:read',
            'marketplace_producers:read',
            'marketplace_product_catalogs:read',
            'marketplace_orders:read',
            'marketplace_orders:create',
            'marketplace_orders:update',
            'marketplace_orders:delete',
            'marketplace_order_items:read',
            'marketplace_order_items:create',
            'marketplace_order_items:update',
            'marketplace_order_items:delete',
        ];
    }

    public function getLevel(): int
    {
        return self::LEVEL;
    }

    public function getDescription(): string
    {
        return self::DESCRIPTION;
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function canBeApplied($column)
    {
        if(self::DB_PREFIX === '*') {
            return true;
        }

        if(Str::startsWith($column, self::DB_PREFIX)) {
            return true;
        }

        return false;
    }

    public function getDbPrefix()
    {
        return self::DB_PREFIX;
    }
}
