<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Support\Carbon;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\Orders;
use NextDeveloper\Marketplace\Database\Models\Products;

/**
 * Market management for the marketplace panel: product and order counts per market, what deleting a
 * market leaves behind, and moving a market's products to another market before it is deleted.
 */
class MarketLifecycleService
{
    /**
     * Order statuses (lowercased, as stores spell them) after which nothing is left to do.
     *
     * @var list<string>
     */
    public const CLOSED_ORDER_STATUSES = ['delivered', 'fulfilled', 'cancelled', 'canceled', 'unsupplied', 'returned', 'refunded'];

    /**
     * Product and 30-day order counts for every market of the current account, keyed by market uuid.
     *
     * @return array<string, array{products: int, published: int, orders_30d: int}>
     */
    public static function stats(): array
    {
        $accountId = UserHelper::currentAccount()->id;

        $markets = Markets::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('iam_account_id', $accountId)
            ->pluck('uuid', 'id');

        $products = Products::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_market_id', $markets->keys())
            ->selectRaw('marketplace_market_id, count(*) as products')
            ->selectRaw('count(*) filter (where is_active and archived_at is null and not coalesce(is_in_maintenance, false)) as published')
            ->groupBy('marketplace_market_id')
            ->get()
            ->keyBy('marketplace_market_id');

        $orders = Orders::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_market_id', $markets->keys())
            ->where('created_at', '>=', Carbon::now()->subDays(30))
            ->selectRaw('marketplace_market_id, count(*) as orders')
            ->groupBy('marketplace_market_id')
            ->pluck('orders', 'marketplace_market_id');

        $stats = [];

        foreach ($markets as $id => $uuid) {
            $stats[$uuid] = [
                'products' => (int) ($products[$id]->products ?? 0),
                'published' => (int) ($products[$id]->published ?? 0),
                'orders_30d' => (int) ($orders[$id] ?? 0),
            ];
        }

        return $stats;
    }

    /**
     * What deleting a market leaves behind: its products (which stay, but lose their storefront) and orders.
     *
     * @return array{products: int, published: int, orders: int, open_orders: int}
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function impact(string $ref): array
    {
        $market = self::ownedMarket($ref, 'read');

        $products = Products::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $market->id);

        $orders = Orders::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $market->id);

        return [
            'products' => (clone $products)->count(),
            'published' => (clone $products)->where('is_active', true)->whereNull('archived_at')->count(),
            'orders' => (clone $orders)->count(),
            'open_orders' => (clone $orders)
                ->where(function ($query) {
                    $query->whereNull('status')
                        ->orWhereRaw(
                            'lower(status) not in ('.implode(', ', array_fill(0, count(self::CLOSED_ORDER_STATUSES), '?')).')',
                            self::CLOSED_ORDER_STATUSES
                        );
                })
                ->count(),
        ];
    }

    /**
     * Moves every product of one market of the current account to another of its markets.
     *
     * @return array{moved: int}
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function moveProducts(string $ref, string $targetRef): array
    {
        if ($ref === $targetRef) {
            throw new NotAllowedException('Choose a different market to move the products to.');
        }

        $market = self::ownedMarket($ref, 'update');
        $target = self::ownedMarket($targetRef, 'update');

        $productIds = Products::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $market->id)
            ->pluck('uuid');

        Products::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $market->id)
            ->update(['marketplace_market_id' => $target->id]);

        foreach ($productIds as $uuid) {
            CacheHelper::deleteKeys(Products::class, $uuid);
        }

        return ['moved' => $productIds->count()];
    }

    /**
     * A market of the current account, checked against the given operation.
     *
     * @throws NotAllowedException|NotFoundException
     */
    private static function ownedMarket(string $ref, string $operation): Markets
    {
        $market = Markets::withoutGlobalScope(LimitScope::class)->where('uuid', $ref)->first();

        if (! $market) {
            throw new NotFoundException('Market not found.');
        }

        if ((int) $market->iam_account_id !== (int) UserHelper::currentAccount()->id || ! UserHelper::can($operation, $market)) {
            throw new NotAllowedException('You are not allowed to change this market.');
        }

        return $market;
    }
}
