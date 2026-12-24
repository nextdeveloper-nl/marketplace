<?php

namespace NextDeveloper\Marketplace\Authorization\Roles;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use NextDeveloper\IAM\Authorization\Roles\AbstractRole;
use NextDeveloper\IAM\Authorization\Roles\IAuthorizationRole;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\IAM\Helpers\UserHelper;

class MarketplaceAdminRole extends AbstractRole implements IAuthorizationRole
{
    public const NAME = 'marketplace-admin';

    public const LEVEL = 100;

    public const DESCRIPTION = 'Marketplace Admin';

    public const DB_PREFIX = 'marketplace';

    /**
     * Applies basic member role sql for Eloquent
     *
     * @return void
     */
    public function apply(Builder $builder, Model $model) {}

    public function checkPrivileges(?Users $users = null)
    {
        // return UserHelper::hasRole(self::NAME, $users);
    }

    public function getModule()
    {
        return 'marketplace';
    }

    public function allowedOperations(): array
    {
        return [
            // leo4#1586: the shared industries list, for the product industries picker (no CRM role needed).
            'crm_industries:read',
            'marketplace_markets_perspective:read',
            'marketplace_order_items_perspective:read',
            'marketplace_product_catalogs_perspective:read',
            'marketplace_products_perspective:read',

            'marketplace_markets:read',
            'marketplace_markets:update',
            'marketplace_markets:create',
            'marketplace_markets:delete',
            'marketplace_products:read',
            'marketplace_products:update',
            'marketplace_products:create',
            'marketplace_products:delete',
            'marketplace_product_catalogs:read',
            'marketplace_product_catalogs:update',
            'marketplace_product_catalogs:create',
            'marketplace_product_catalogs:delete',
            // Stock history (leo4#1396): append-only, so no update / delete.
            'marketplace_stock_movements:read',
            'marketplace_stock_movements:create',
            // Product families (leo4#1397).
            'marketplace_product_relations:read',
            'marketplace_product_relations:create',
            'marketplace_product_relations:update',
            'marketplace_product_relations:delete',
            'marketplace_subscriptions:read',
            'marketplace_subscriptions:update',
            'marketplace_subscriptions:create',
            'marketplace_subscriptions:delete',
            'marketplace_providers:read',
            'marketplace_providers:update',
            'marketplace_providers:create',
            'marketplace_providers:delete',
            'marketplace_orders:read',
            'marketplace_orders:update',
            'marketplace_orders:create',
            'marketplace_orders:delete',
            'marketplace_order_items:read',
            'marketplace_order_items:update',
            'marketplace_order_items:create',
            'marketplace_order_items:delete',
            'marketplace_product_mappings:read',
            'marketplace_product_mappings:update',
            'marketplace_product_mappings:create',
            'marketplace_product_mappings:delete',
            'marketplace_product_catalog_mappings:read',
            'marketplace_product_catalog_mappings:update',
            'marketplace_product_catalog_mappings:create',
            'marketplace_product_catalog_mappings:delete',
            'marketplace_customer_mappings:read',
            'marketplace_customer_mappings:update',
            'marketplace_customer_mappings:create',
            'marketplace_customer_mappings:delete',
            'marketplace_provider_sync_states:read',
            'marketplace_provider_sync_states:update',
            'marketplace_provider_sync_states:create',
            'marketplace_provider_sync_states:delete',
            'marketplace_webhook_events:read',
            'marketplace_webhook_events:update',
            'marketplace_webhook_events:create',
            'marketplace_webhook_events:delete',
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
        if (self::DB_PREFIX === '*') {
            return true;
        }

        if (Str::startsWith($column, self::DB_PREFIX)) {
            return true;
        }

        return false;
    }

    public function getDbPrefix()
    {
        return self::DB_PREFIX;
    }
}
