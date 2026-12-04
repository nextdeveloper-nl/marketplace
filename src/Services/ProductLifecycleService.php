<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\Events\Services\Events;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\Orders;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogMappings;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Database\Models\ProductMappings;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\Providers;
use NextDeveloper\Marketplace\Database\Models\Subscriptions;

/**
 * Product lifecycle for the marketplace panel: archive / unarchive, restoring a deleted product, the
 * "what does removing this touch" summary and the per-market counts shown above the product list.
 *
 * Lifecycle is derived from the flags the product already has, in this order:
 * archived (archived_at set) > draft (not active) > maintenance (active, in maintenance) > published.
 */
class ProductLifecycleService
{
    public const LIFECYCLES = ['published', 'draft', 'maintenance', 'archived'];

    /**
     * The lifecycle a product is in.
     */
    public static function lifecycleOf(Model $product): string
    {
        if ($product->archived_at) {
            return 'archived';
        }

        if (! $product->is_active) {
            return 'draft';
        }

        return $product->is_in_maintenance ? 'maintenance' : 'published';
    }

    /**
     * Moves a product to a lifecycle by setting the flags behind it. Archiving also deactivates the
     * product, so every public listing (which requires is_active) drops it without further checks.
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function setLifecycle(string $ref, string $lifecycle): Products
    {
        if (! in_array($lifecycle, self::LIFECYCLES, true)) {
            throw new NotAllowedException('Unknown lifecycle. Use one of: '.implode(', ', self::LIFECYCLES).'.');
        }

        $product = self::ownedProduct($ref, 'update');

        $attributes = match ($lifecycle) {
            'published' => ['archived_at' => null, 'is_active' => true, 'is_in_maintenance' => false],
            'maintenance' => ['archived_at' => null, 'is_active' => true, 'is_in_maintenance' => true],
            'draft' => ['archived_at' => null, 'is_active' => false],
            'archived' => ['archived_at' => $product->archived_at ?? Carbon::now(), 'is_active' => false],
        };

        $product->update($attributes);

        CacheHelper::deleteKeys(Products::class, $product->uuid);

        return $product->fresh();
    }

    /**
     * Brings back a soft-deleted product together with the plans and store links that were removed
     * with it (rows deleted in the same moment), leaving anything deleted earlier alone.
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function restore(string $ref): Products
    {
        $product = Products::onlyTrashed()->where('uuid', $ref)->first();

        if (! $product) {
            throw new NotFoundException('Deleted product not found.');
        }

        // Whoever may delete a product may undo that delete.
        if (! UserHelper::can('delete', $product)) {
            throw new NotAllowedException('You are not allowed to restore this product.');
        }

        $deletedAt = $product->deleted_at;

        $catalogIds = ProductCatalogs::onlyTrashed()
            ->withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_product_id', $product->id)
            ->where('deleted_at', $deletedAt)
            ->pluck('id');

        ProductCatalogs::onlyTrashed()
            ->withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('id', $catalogIds)
            ->update(['deleted_at' => null]);

        ProductCatalogMappings::onlyTrashed()
            ->withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_product_catalog_id', $catalogIds)
            ->where('deleted_at', $deletedAt)
            ->update(['deleted_at' => null]);

        ProductMappings::onlyTrashed()
            ->withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_product_id', $product->id)
            ->where('deleted_at', $deletedAt)
            ->update(['deleted_at' => null]);

        Products::onlyTrashed()
            ->withoutGlobalScope(LimitScope::class)
            ->where('id', $product->id)
            ->update(['deleted_at' => null]);

        CacheHelper::deleteKeys(Products::class, $product->uuid);

        $product = $product->fresh();

        Events::fire('restored:NextDeveloper\Marketplace\Products', $product);

        return $product;
    }

    /**
     * Soft-deletes what belongs to a product when the product itself is soft-deleted: its plans, the
     * plans' store links and the product's store links. They get the product's deleted_at, which is
     * how restore() finds exactly these rows again. Called from ProductsObserver::deleted().
     */
    public static function cascadeSoftDelete(Products $product): void
    {
        $deletedAt = $product->deleted_at ?? Carbon::now();

        $catalogIds = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_product_id', $product->id)
            ->pluck('id');

        ProductCatalogMappings::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_product_catalog_id', $catalogIds)
            ->update(['deleted_at' => $deletedAt]);

        ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('id', $catalogIds)
            ->update(['deleted_at' => $deletedAt]);

        ProductMappings::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_product_id', $product->id)
            ->update(['deleted_at' => $deletedAt]);
    }

    /**
     * What removing a product touches, for the archive / delete dialog.
     *
     * @return array{plans: int, orders: int, open_orders: int, active_subscriptions: int, store_links: array<int, array{provider_id: string, name: ?string, adapter: ?string}>, lifecycle: string}
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function impact(string $ref): array
    {
        $product = self::ownedProduct($ref, 'read');

        $catalogIds = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_product_id', $product->id)
            ->pluck('id');

        $orders = Orders::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_product_id', $product->id);

        $openOrders = (clone $orders)
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhereRaw('lower(status) not in (?, ?, ?)', ['delivered', 'cancelled', 'fulfilled']);
            })
            ->count();

        $activeSubscriptions = Subscriptions::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_product_catalog_id', $catalogIds)
            ->where('is_valid', true)
            ->where(function ($query) {
                $query->whereNull('subscription_ends_at')->orWhere('subscription_ends_at', '>', Carbon::now());
            })
            ->count();

        $providerIds = ProductMappings::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_product_id', $product->id)
            ->pluck('marketplace_provider_id')
            ->unique();

        $storeLinks = Providers::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('id', $providerIds)
            ->get(['uuid', 'name', 'adapter'])
            ->map(fn (Providers $provider) => [
                'provider_id' => $provider->uuid,
                'name' => $provider->name,
                'adapter' => $provider->adapter,
            ])
            ->values()
            ->all();

        return [
            'lifecycle' => self::lifecycleOf($product),
            'plans' => $catalogIds->count(),
            'orders' => $orders->count(),
            'open_orders' => $openOrders,
            'active_subscriptions' => $activeSubscriptions,
            'store_links' => $storeLinks,
        ];
    }

    /**
     * Counts for the products page of one market the current account owns: products per lifecycle,
     * products in the trash, plan SKUs used by more than one product and products with no plan.
     *
     * @return array{lifecycles: array<string, int>, total: int, trashed: int, duplicate_skus: array<int, array{sku: string, products: array<int, string>}>, without_plans: array<int, string>}
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function stats(string $marketRef): array
    {
        $market = Markets::withoutGlobalScope(LimitScope::class)->where('uuid', $marketRef)->first();

        if (! $market) {
            throw new NotFoundException('Market not found.');
        }

        if ((int) $market->iam_account_id !== (int) UserHelper::currentAccount()->id) {
            throw new NotAllowedException('Only the owner of a market can see its product stats.');
        }

        $products = Products::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $market->id)
            ->get(['id', 'uuid', 'is_active', 'is_in_maintenance', 'archived_at']);

        $lifecycles = array_fill_keys(self::LIFECYCLES, 0);

        foreach ($products as $product) {
            $lifecycles[self::lifecycleOf($product)]++;
        }

        $uuidById = $products->pluck('uuid', 'id');

        $catalogs = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_product_id', $uuidById->keys())
            ->get(['marketplace_product_id', 'sku']);

        $duplicateSkus = $catalogs
            ->filter(fn ($catalog) => trim((string) $catalog->sku) !== '')
            ->groupBy(fn ($catalog) => trim((string) $catalog->sku))
            ->map(fn ($group) => $group->pluck('marketplace_product_id')->unique()->values())
            ->filter(fn ($productIds) => $productIds->count() > 1)
            ->map(fn ($productIds, $sku) => [
                'sku' => (string) $sku,
                'products' => $productIds->map(fn ($id) => $uuidById[$id])->all(),
            ])
            ->values()
            ->all();

        $withPlans = $catalogs->pluck('marketplace_product_id')->unique()->flip();

        $withoutPlans = $products
            ->filter(fn (Products $product) => ! isset($withPlans[$product->id]) && ! $product->archived_at)
            ->pluck('uuid')
            ->values()
            ->all();

        $trashed = Products::onlyTrashed()
            ->withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $market->id)
            ->count();

        return [
            'total' => $products->count(),
            'lifecycles' => $lifecycles,
            'trashed' => $trashed,
            'duplicate_skus' => $duplicateSkus,
            'without_plans' => $withoutPlans,
        ];
    }

    /**
     * The current account's deleted products, newest first, for the Trash filter on the products page.
     *
     * @return array<int, array{id: string, name: ?string, marketplace_market_id: ?string, deleted_at: ?string}>
     */
    public static function trash(?string $marketRef = null): array
    {
        $query = Products::onlyTrashed()
            ->withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('iam_account_id', UserHelper::currentAccount()->id)
            ->orderByDesc('deleted_at')
            ->limit(200);

        if ($marketRef) {
            $market = Markets::withoutGlobalScope(LimitScope::class)->where('uuid', $marketRef)->first();
            $query->where('marketplace_market_id', $market?->id ?? 0);
        }

        $markets = Markets::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->pluck('uuid', 'id');

        return $query->get(['uuid', 'name', 'marketplace_market_id', 'deleted_at'])
            ->map(fn (Products $product) => [
                'id' => $product->uuid,
                'name' => $product->name,
                'marketplace_market_id' => $markets[$product->marketplace_market_id] ?? null,
                'deleted_at' => $product->deleted_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * A product of the current account, checked against the given operation.
     *
     * @throws NotAllowedException|NotFoundException
     */
    private static function ownedProduct(string $ref, string $operation): Products
    {
        $product = Products::where('uuid', $ref)->first();

        if (! $product) {
            throw new NotFoundException('Product not found.');
        }

        if ((int) $product->iam_account_id !== (int) UserHelper::currentAccount()->id || ! UserHelper::can($operation, $product)) {
            throw new NotAllowedException('You are not allowed to change this product.');
        }

        return $product;
    }
}
