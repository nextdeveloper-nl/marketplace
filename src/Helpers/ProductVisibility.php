<?php

namespace NextDeveloper\Marketplace\Helpers;

use Illuminate\Database\Eloquent\Builder;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\Products;

/**
 * What an account may see of other accounts' products and plans. The marketplace roles add this to "my own account".
 *
 * A public market does not make its products public: each product has its own `is_public`.
 */
final class ProductVisibility
{
    /**
     * Public, active products of public markets. For marketplace_products and its perspective.
     */
    public static function orPublicProducts(Builder $builder): Builder
    {
        return $builder->orWhere(fn (Builder $query) => $query
            ->where('is_public', true)
            ->where('is_active', true)
            ->whereIn(
                'marketplace_market_id',
                Markets::withoutGlobalScopes([AuthorizationScope::class, LimitScope::class])
                    ->where('is_public', true)
                    ->select('id')
            ));
    }

    /**
     * Public plans of public products. For marketplace_product_catalogs and its perspective.
     *
     * A plan is public by default, so its own flag alone would show the name and price of a private product's plans.
     */
    public static function orPublicPlans(Builder $builder): Builder
    {
        return $builder->orWhere(fn (Builder $query) => $query
            ->where('is_public', true)
            ->whereIn(
                'marketplace_product_id',
                Products::withoutGlobalScopes([AuthorizationScope::class, LimitScope::class])
                    ->where('is_public', true)
                    ->select('id')
            ));
    }
}
