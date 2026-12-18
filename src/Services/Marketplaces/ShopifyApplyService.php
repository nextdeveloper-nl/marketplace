<?php

namespace NextDeveloper\Marketplace\Services\Marketplaces;

use NextDeveloper\Marketplace\Services\ProductImagesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Database\Models\Currencies;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\CustomerMappings;
use NextDeveloper\Marketplace\Database\Models\OrderItems;
use NextDeveloper\Marketplace\Database\Models\Orders;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogMappings;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Database\Models\ProductMappings;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\Providers;
use NextDeveloper\Marketplace\Helpers\ShopifyCustomerResolver;

/**
 * Applies one normalized Shopify record to the local model graph.
 *
 * This is deliberately separate from the jobs that fetch. The scheduled pull
 * (SyncShopify*Job) and the webhook processor (ProcessShopifyWebhookJob) must
 * apply a record identically — same echo-loop fingerprint, same ordering guard,
 * same quiet writes — and the only way to guarantee that is for both to call
 * the same code. The jobs own iteration, counting and cursors; this owns what
 * a single record does to the database.
 *
 * Every write here is quiet (saveQuietly / updateQuietly). That is layer 2 of
 * the echo-loop guard: an inbound apply must not fire observers that would
 * queue an outbound push, which Shopify would send straight back to us.
 */
class ShopifyApplyService
{
    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const SKIPPED = 'skipped';

    public const APPLIED = 'applied';

    public const UNCHANGED = 'unchanged';

    public const STALE_REMOTE = 'stale_remote';

    public const LOCAL_NEWER = 'local_newer';

    public const UNMAPPED = 'unmapped';

    public const DELETED = 'deleted';

    public const NOT_FOUND = 'not_found';

    /** @var array<string, int|null> */
    private array $currencyCache = [];

    public function __construct(private readonly Providers $provider, private readonly ?int $marketCurrencyId = null) {}

    // -------------------------------------------------------------------------
    // Products and variants
    // -------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $n  Output of ShopifyAdapter::normalizeProductData()
     */
    public function applyProduct(array $n, bool $dryRun = false): string
    {
        $mapping = ProductMappings::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_provider_id', $this->provider->id)
            ->where('external_product_id', $n['external_id'])
            ->first();

        // Echo-loop layer 1: an identical payload is our own write coming back.
        if ($mapping && $mapping->sync_hash === $n['sync_hash']) {
            if (! $dryRun) {
                $mapping->last_synced_at = Carbon::now();
                $mapping->saveQuietly();
            }

            return self::SKIPPED;
        }

        // Ordering guard: Shopify does not order webhook deliveries.
        if ($mapping && $this->isStale($mapping->external_updated_at, $n['external_updated_at'])) {
            return self::SKIPPED;
        }

        if ($dryRun) {
            return $mapping ? self::UPDATED : self::CREATED;
        }

        $product = $mapping
            ? Products::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)->find($mapping->marketplace_product_id)
            : null;

        // A product that began life locally (see ShopifyProductCreateService) keeps its market, visibility, active
        // flag and ownership: Shopify's DRAFT status or the connection's market must never move it out of its listing.
        $localOrigin = $product !== null && self::isLocalOrigin($product);

        $attributes = [
            'name' => (string) $n['name'],
            'description' => (string) ($n['description'] ?? ''),
            'is_active' => (bool) $n['is_active'],
            'is_public' => false,
            'tags' => $n['tags'] ?: null,
            'marketplace_market_id' => $this->provider->marketplace_market_id,
            'marketplace_provider_id' => $this->provider->id,
            'iam_account_id' => $this->provider->iam_account_id,
            'iam_user_id' => $this->provider->iam_user_id,
            'metadata' => [
                'shopify' => [
                    'external_id' => $n['external_id'],
                    'handle' => $n['slug'],
                    'vendor' => $n['vendor'],
                    'category_name' => $n['category_name'],
                    'images' => $n['images'],
                ],
            ],
        ];

        if ($localOrigin) {
            unset(
                $attributes['is_active'],
                $attributes['is_public'],
                $attributes['marketplace_market_id'],
                $attributes['marketplace_provider_id'],
                $attributes['iam_account_id'],
                $attributes['iam_user_id']
            );

            // Merge instead of replace, so the origin marker and anything else recorded survives.
            $attributes['metadata'] = array_replace_recursive(
                is_array($product->metadata) ? $product->metadata : [],
                $attributes['metadata']
            );
        }

        $outcome = self::UPDATED;

        if (! $product) {
            $product = new Products;
            // The Shopify handle is unique per shop only, while marketplace
            // slugs are platform-wide, so it is suffixed deterministically.
            $attributes['slug'] = Str::slug(($n['slug'] ?: $n['name']) ?: 'shopify-product')
                .'-'.substr(hash('sha256', $this->provider->id.':'.$n['external_id']), 0, 6);
            $outcome = self::CREATED;
        }

        $product->fill($attributes);
        $product->saveQuietly();

        // Added: mirror the listing's images into the product's media (references only, nothing is copied) so they
        // show up in include=media. A failure here must never fail the product sync itself.
        try {
            ProductImagesService::syncProviderImages($product, 'shopify', (array) ($n['images'] ?? []));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(__METHOD__.' - image sync failed', ['product' => $product->uuid, 'error' => $e->getMessage()]);
        }

        if (! $mapping) {
            $mapping = new ProductMappings;
            $mapping->fill([
                'marketplace_provider_id' => $this->provider->id,
                'external_product_id' => (string) $n['external_id'],
                'marketplace_product_id' => $product->id,
            ]);
        } else {
            $mapping->marketplace_product_id = $product->id;
        }

        $mapping->sync_hash = $n['sync_hash'];
        $mapping->external_updated_at = $n['external_updated_at'];
        $mapping->last_synced_at = Carbon::now();
        $mapping->saveQuietly();

        foreach ($n['variants'] as $variant) {
            $this->applyVariant($product, $variant, (string) $n['name']);
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $variant
     */
    /**
     * Whether this product was created from a local record (ShopifyProductCreateService), not pulled from the shop.
     */
    public static function isLocalOrigin(Products $product): bool
    {
        return data_get($product->metadata, 'shopify.origin') === 'local';
    }

    public function applyVariant(Products $product, array $variant, string $productName): string
    {
        $mapping = ProductCatalogMappings::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_provider_id', $this->provider->id)
            ->where('external_catalog_id', $variant['external_id'])
            ->first();

        if ($mapping && $mapping->sync_hash === $variant['sync_hash']) {
            $mapping->last_synced_at = Carbon::now();
            $mapping->saveQuietly();

            return self::SKIPPED;
        }

        if ($mapping && $this->isStale($mapping->external_updated_at, $variant['external_updated_at'])) {
            return self::SKIPPED;
        }

        $catalog = $mapping
            ? ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)->find($mapping->marketplace_product_catalog_id)
            : null;

        $name = $variant['name'] && $variant['name'] !== 'Default Title'
            ? $productName.' — '.$variant['name']
            : $productName;

        $isNew = $catalog === null;
        $catalog ??= new ProductCatalogs;

        $attributes = [
            'name' => $name,
            'marketplace_product_id' => $product->id,
            'price' => (float) $variant['price'],
            'sku' => $variant['sku'],
            'common_currency_id' => $this->marketCurrencyId,
            'is_public' => false,
            'iam_account_id' => $product->iam_account_id,
            'iam_user_id' => $product->iam_user_id,
            'args' => [
                'shopify' => [
                    'external_variant_id' => $variant['external_id'],
                    'options' => $variant['options'],
                    'compare_at_price' => $variant['compare_at_price'],
                    'is_inventory_tracked' => $variant['is_inventory_tracked'],
                    /*
                     * The price Shopify holds right now. The push side compares
                     * the local price against this to decide whether a variant
                     * needs writing, so it has to be refreshed here too — this
                     * write would otherwise erase it and make every push
                     * rewrite every price.
                     */
                    'pushed_price' => (float) $variant['price'],
                ],
            ],
        ];

        /*
         * applyVariant rewrites args wholesale, so anything the inventory path
         * records there has to be carried across explicitly — otherwise a
         * product sync silently erases the marker and stock edits start losing
         * again, which is exactly how pushed_price was lost before it.
         */
        $syncedQuantity = data_get($catalog->args, 'shopify.synced_quantity');

        if ($syncedQuantity !== null) {
            $attributes['args']['shopify']['synced_quantity'] = (int) $syncedQuantity;
        }

        if ($isNew) {
            $attributes['args']['shopify']['synced_quantity'] = (int) $variant['quantity_in_inventory'];
        }

        /*
         * Stock is seeded on create only. variant.inventoryQuantity is the sum
         * across every location, while a connection is pinned to one, so on a
         * multi-location product the two disagree by design. Re-applying it on
         * every product sync would clobber the pinned-location figure the
         * inventory path just wrote, and the two schedules would flap against
         * each other. Inventory owns this column after creation.
         */
        if ($isNew) {
            $attributes['quantity_in_inventory'] = (int) $variant['quantity_in_inventory'];
        }

        // An existing catalog entry of a locally-created product keeps its own name, currency, visibility and
        // ownership; only what Shopify genuinely owns (price, SKU, options) comes across, merged into args.
        if (! $isNew && self::isLocalOrigin($product)) {
            unset(
                $attributes['name'],
                $attributes['common_currency_id'],
                $attributes['is_public'],
                $attributes['iam_account_id'],
                $attributes['iam_user_id']
            );

            $attributes['args'] = array_replace_recursive(is_array($catalog->args) ? $catalog->args : [], $attributes['args']);
        }

        $catalog->fill($attributes);
        $catalog->saveQuietly();

        if (! $mapping) {
            $mapping = new ProductCatalogMappings;
            $mapping->fill([
                'marketplace_provider_id' => $this->provider->id,
                'external_catalog_id' => (string) $variant['external_id'],
                'marketplace_product_catalog_id' => $catalog->id,
            ]);
        } else {
            $mapping->marketplace_product_catalog_id = $catalog->id;
        }

        $mapping->sync_hash = $variant['sync_hash'];
        $mapping->external_updated_at = $variant['external_updated_at'];
        $mapping->last_synced_at = Carbon::now();
        $mapping->external_inventory_item_id = $variant['external_inventory_item_id'];
        $mapping->saveQuietly();

        return $isNew ? self::CREATED : self::UPDATED;
    }

    /**
     * Added: link an existing LOCAL product to a product already on the shop (see ShopifyLinkService).
     *
     * Unlike the eBay link, the mapping is baselined with the shop's current hash and timestamp.
     * Left empty, the next pull would see the shop as "changed" and overwrite the local name,
     * description and prices without asking; baselined, nothing moves until one side changes
     * after the link, and the link result lists what differs right now.
     *
     * @param  array<string, mixed>  $n  Output of ShopifyAdapter::normalizeProductData()
     */
    public function linkProduct(Products $product, array $n): ProductMappings
    {
        $mapping = new ProductMappings;
        $mapping->fill([
            'marketplace_provider_id' => $this->provider->id,
            'external_product_id' => (string) $n['external_id'],
            'marketplace_product_id' => $product->id,
        ]);
        $mapping->sync_hash = $n['sync_hash'];
        $mapping->external_updated_at = $n['external_updated_at'];
        $mapping->last_synced_at = Carbon::now();
        $mapping->saveQuietly();

        return $mapping;
    }

    /**
     * Added: link one local catalog entry to a Shopify variant (see linkProduct()).
     *
     * pushed_price records the shop's current price, so only a price edited after the link is
     * pushed. synced_quantity is left unset on purpose: the local row then counts as unedited, so
     * the first inventory pull takes the shop's stock instead of the local figure overwriting it.
     *
     * @param  array<string, mixed>  $variant  One entry of normalizeProductData()['variants']
     */
    public function linkVariant(ProductCatalogs $catalog, array $variant): ProductCatalogMappings
    {
        $mapping = new ProductCatalogMappings;
        $mapping->fill([
            'marketplace_provider_id' => $this->provider->id,
            'external_catalog_id' => (string) $variant['external_id'],
            'marketplace_product_catalog_id' => $catalog->id,
        ]);
        $mapping->sync_hash = $variant['sync_hash'];
        $mapping->external_updated_at = $variant['external_updated_at'];
        $mapping->last_synced_at = Carbon::now();
        $mapping->external_inventory_item_id = $variant['external_inventory_item_id'];
        $mapping->saveQuietly();

        $args = is_array($catalog->args) ? $catalog->args : [];
        $args['shopify']['external_variant_id'] = $variant['external_id'];
        $args['shopify']['pushed_price'] = (float) $variant['price'];
        self::stampArgs($catalog, $args);

        return $mapping;
    }

    // -------------------------------------------------------------------------
    // Inventory
    // -------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $level  One entry from ShopifyAdapter::fetchInventoryLevels()
     */
    public function applyInventoryLevel(array $level, bool $dryRun = false): string
    {
        $mapping = ProductCatalogMappings::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_provider_id', $this->provider->id)
            ->where(function ($query) use ($level) {
                $query->where('external_inventory_item_id', $level['external_inventory_item_id']);

                if (! empty($level['external_variant_id'])) {
                    $query->orWhere('external_catalog_id', $level['external_variant_id']);
                }
            })
            ->first();

        if (! $mapping) {
            return self::UNMAPPED;
        }

        $catalog = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->find($mapping->marketplace_product_catalog_id);

        if (! $catalog) {
            return self::UNMAPPED;
        }

        $available = (int) $level['available'];

        if ((int) $catalog->quantity_in_inventory === $available) {
            /*
             * Both sides already hold this number, so record that agreement
             * even though nothing changed. Without this a row that has simply
             * never differed carries no marker, and the authority rule falls
             * back to comparing second-granular timestamps — which is the
             * ambiguity the marker exists to remove.
             */
            if (! $dryRun && data_get($catalog->args, 'shopify.synced_quantity') !== $available) {
                self::stampArgs($catalog, self::withSyncedQuantity($catalog->args, $available));
            }

            return self::UNCHANGED;
        }

        /*
         * There is deliberately no ordering guard here, unlike products and
         * orders.
         *
         * It used to reject a level whose updatedAt was not beyond the one we
         * had already applied. That protects against an out-of-order *payload*,
         * and inventory never applies one: the scheduled pull reads every level
         * as it stands now, and the webhook processor re-fetches the item by id
         * rather than trusting the delivered body. Both therefore carry current
         * truth, never a replay.
         *
         * Meanwhile inventoryLevel.updatedAt does not reliably move when the
         * quantity does (measured against the dev store), so the guard was
         * discarding genuine changes as "stale" and the stock stayed wrong
         * until somebody edited it again. A guard against an impossible failure
         * that causes a real one is worse than no guard.
         *
         * Conflicts are still resolved, by the authority rule below.
         */

        /*
         * leo is the inventory authority, so a genuine local edit newer than the
         * remote level wins and is pushed back by the push jobs.
         *
         * "Genuine" is load-bearing: our own writes bump catalogs.updated_at
         * too, so comparing it against the remote level directly would mark
         * every row locally-newer the moment we touched it, and inventory pull
         * would silently never apply again. mapping.last_synced_at is written
         * immediately after each of our writes, so an updated_at beyond it is
         * somebody else's edit.
         */
        $isLocalEdit = $this->isLocallyEdited($catalog, $mapping);

        if ($isLocalEdit) {
            return self::LOCAL_NEWER;
        }

        if ($dryRun) {
            return self::APPLIED;
        }

        $catalog->updateQuietly([
            'quantity_in_inventory' => $available,
            'args' => self::withSyncedQuantity($catalog->args, $available),
        ]);

        $mapping->external_inventory_item_id = $mapping->external_inventory_item_id
            ?: $level['external_inventory_item_id'];
        $mapping->external_updated_at = $level['external_updated_at'];
        $mapping->last_synced_at = Carbon::now();
        $mapping->saveQuietly();

        return self::APPLIED;
    }

    /**
     * Has a person changed this stock level here since we last agreed with
     * Shopify about it?
     *
     * Timestamps cannot answer this. catalogs.updated_at and
     * mapping.last_synced_at are second-granular, and our own inbound write
     * moves both, so an edit landing in the same second as a sync is
     * indistinguishable from the sync itself — the edit then loses and is
     * quietly overwritten on the next pull. That is the shape of "my stock
     * change did not reach Shopify".
     *
     * So the quantity we last agreed on is recorded on the row and compared
     * exactly. No clock, no granularity, no ambiguity. The timestamp test
     * remains only as a fallback for rows written before the marker existed.
     */
    private function isLocallyEdited(ProductCatalogs $catalog, ProductCatalogMappings $mapping): bool
    {
        $synced = data_get($catalog->args, 'shopify.synced_quantity');

        if ($synced !== null) {
            return (int) $catalog->quantity_in_inventory !== (int) $synced;
        }

        $localEditedAt = $catalog->updated_at ? Carbon::parse($catalog->updated_at) : null;
        $lastSyncedAt = $mapping->last_synced_at ? Carbon::parse($mapping->last_synced_at) : null;

        return $localEditedAt !== null
            && ($lastSyncedAt === null || $localEditedAt->greaterThan($lastSyncedAt));
    }

    /**
     * Stamp the quantity both sides now agree on, preserving the rest of args.
     *
     * @param  mixed  $args
     * @return array<string, mixed>
     */
    public static function withSyncedQuantity($args, int $quantity): array
    {
        $args = is_array($args) ? $args : [];
        $args['shopify']['synced_quantity'] = $quantity;

        return $args;
    }

    /**
     * Write sync bookkeeping into args WITHOUT moving updated_at.
     *
     * updated_at on a catalogue row means "a person changed this here", and the
     * catalogue push sweep reads it that way when deciding what to send. A
     * marker recording what we already agreed with Shopify is the opposite of a
     * human edit, so bumping the timestamp for it makes every reconciled row
     * look edited — enough of them at once that the sweep's change-ratio rail
     * aborts the run, which is how this was caught.
     */
    public static function stampArgs(ProductCatalogs $catalog, array $args): void
    {
        $catalog->timestamps = false;
        $catalog->updateQuietly(['args' => $args]);
        $catalog->timestamps = true;
    }

    // -------------------------------------------------------------------------
    // Customers
    // -------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $n  Output of ShopifyAdapter::normalizeCustomerData()
     */
    public function applyCustomer(array $n, bool $dryRun = false): ?CustomerMappings
    {
        return ShopifyCustomerResolver::resolve($this->provider, $n, $dryRun);
    }

    // -------------------------------------------------------------------------
    // Orders
    // -------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $n  Output of ShopifyAdapter::normalizeOrderData()
     */
    public function applyOrder(array $n, bool $dryRun = false): string
    {
        $existing = Orders::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_provider_id', $this->provider->id)
            ->where('external_order_id', $n['external_order_id'])
            ->first();

        if ($existing && data_get($existing->marketplace_metadata, 'sync_hash') === $n['sync_hash']) {
            return self::SKIPPED;
        }

        if ($existing && $this->isStale(data_get($existing->marketplace_metadata, 'external_updated_at'), $n['external_updated_at'])) {
            return self::SKIPPED;
        }

        if ($dryRun) {
            return $existing ? self::UPDATED : self::CREATED;
        }

        $customerUserId = null;

        if (! empty($n['customer']['email'])) {
            $customerUserId = $this->applyCustomer($n['customer'])?->iam_user_id;
        }

        $order = $existing ?? new Orders;
        $order->fill([
            'marketplace_market_id' => $this->provider->marketplace_market_id,
            'marketplace_provider_id' => $this->provider->id,
            'external_order_id' => (string) $n['external_order_id'],
            'external_order_number' => (string) $n['external_order_number'],
            'status' => $n['status'],
            'ordered_at' => $n['ordered_at'],
            'cancelled_at' => $n['cancelled_at'],
            'customer_note' => $n['customer_note'],
            'subtotal_amount' => $n['subtotal_amount'],
            'tax_amount' => $n['tax_amount'],
            'discount_amount' => $n['discount_amount'],
            'delivery_fee' => $n['delivery_fee'],
            'total_amount' => $n['total_amount'],
            'customer_data' => $n['customer'],
            'delivery_address' => $n['delivery_address'],
            'marketplace_metadata' => [
                'sync_hash' => $n['sync_hash'],
                'external_updated_at' => $n['external_updated_at']?->toIso8601String(),
                'financial_status' => data_get($n['raw_order_data'], 'displayFinancialStatus'),
                'fulfillment_status' => data_get($n['raw_order_data'], 'displayFulfillmentStatus'),
                'billing_address' => $n['billing_address'],
                'shop_currency_code' => $n['shop_currency_code'],
                'presentment_currency_code' => $n['presentment_currency_code'],
            ],
            'raw_order_data' => $n['raw_order_data'],
            'last_synced_at' => Carbon::now(),
            'tags' => [$this->provider->name],
            'provider' => 'Shopify',
            'iam_account_id' => $this->provider->iam_account_id,
            'iam_user_id' => $this->provider->iam_user_id,
        ]);

        // Added by the phase-1 schema script, so not in the generated $fillable.
        $order->customer_iam_user_id = $customerUserId;
        $order->presentment_total_amount = $n['presentment_total_amount'];
        $order->presentment_currency_id = $this->currencyId($n['presentment_currency_code']);
        $order->saveQuietly();

        $this->applyLineItems($order, $n['line_items']);

        return $existing ? self::UPDATED : self::CREATED;
    }

    /**
     * Line items are rebuilt on every apply: a Shopify order edit can add,
     * remove and requantify lines, and the local rows carry no state of their
     * own, so a deterministic rebuild beats diffing.
     *
     * @param  array<int, array<string, mixed>>  $lineItems
     */
    private function applyLineItems(Orders $order, array $lineItems): void
    {
        OrderItems::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_order_id', $order->id)
            ->forceDelete();

        foreach ($lineItems as $line) {
            $catalogId = null;

            if (! empty($line['external_variant_id'])) {
                $catalogId = ProductCatalogMappings::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
                    ->where('marketplace_provider_id', $this->provider->id)
                    ->where('external_catalog_id', $line['external_variant_id'])
                    ->value('marketplace_product_catalog_id');
            }

            try {
                $item = new OrderItems;
                $item->fill([
                    'marketplace_order_id' => $order->id,
                    'marketplace_product_catalog_id' => $catalogId,
                    'quantity' => (int) $line['quantity'],
                    'price_per_item' => $line['price_per_item'],
                    'total_price' => $line['total_price'],
                    'item_data' => $line['item_data'] + [
                        'external_line_id' => $line['external_line_id'],
                        'external_variant_id' => $line['external_variant_id'],
                        'sku' => $line['sku'],
                    ],
                    'iam_account_id' => $order->iam_account_id,
                    'iam_user_id' => $order->iam_user_id,
                ]);
                $item->saveQuietly();
            } catch (\Throwable $e) {
                // An unmappable line must not cost us the order itself; it
                // survives in raw_order_data and in this log.
                Log::warning(__METHOD__.' - could not persist order item', [
                    'marketplace_order_id' => $order->id,
                    'external_line_id' => $line['external_line_id'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    // -------------------------------------------------------------------------
    // Deletions
    // -------------------------------------------------------------------------

    /**
     * Soft-delete a product and its variants after a Shopify delete.
     *
     * Delete webhooks carry only an id, and Shopify has no deleted_at, so this
     * is also what the nightly reconciliation sweep calls for ids that have
     * vanished from the remote catalogue.
     */
    public function deleteProduct(string $externalId): string
    {
        $mapping = ProductMappings::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_provider_id', $this->provider->id)
            ->where('external_product_id', $externalId)
            ->first();

        if (! $mapping) {
            return self::NOT_FOUND;
        }

        $product = Products::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)->find($mapping->marketplace_product_id);

        if ($product) {
            $catalogIds = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
                ->where('marketplace_product_id', $product->id)
                ->pluck('id');

            ProductCatalogMappings::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
                ->whereIn('marketplace_product_catalog_id', $catalogIds)
                ->delete();

            ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
                ->whereIn('id', $catalogIds)
                ->delete();

            // Deactivated as well as soft-deleted: anything reading products
            // without honouring the soft delete must still not offer it.
            $product->updateQuietly(['is_active' => false]);
            $product->delete();
        }

        $mapping->delete();

        return self::DELETED;
    }

    public function deleteCustomerMapping(string $externalCustomerId): string
    {
        $mapping = CustomerMappings::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_provider_id', $this->provider->id)
            ->where('external_customer_id', $externalCustomerId)
            ->first();

        if (! $mapping) {
            return self::NOT_FOUND;
        }

        /*
         * Only the mapping goes. The iam_users row is a platform identity that
         * may own orders and, once promoted, CRM data; erasing it because a
         * merchant deleted their copy of the contact would delete somebody
         * else's records. GDPR erasure is the customers/redact topic, which is
         * handled explicitly rather than inferred from a delete.
         */
        $mapping->delete();

        return self::DELETED;
    }

    /**
     * Mark a local order cancelled after an orders/delete or orders/cancelled.
     */
    public function cancelOrder(string $externalOrderId): string
    {
        $order = Orders::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_provider_id', $this->provider->id)
            ->where('external_order_id', $externalOrderId)
            ->first();

        if (! $order) {
            return self::NOT_FOUND;
        }

        $order->updateQuietly([
            'status' => 'cancelled',
            'cancelled_at' => $order->cancelled_at ?: Carbon::now(),
            'last_synced_at' => Carbon::now(),
        ]);

        return self::DELETED;
    }

    // -------------------------------------------------------------------------

    /**
     * Is the incoming record older than what we already applied?
     */
    private function isStale(mixed $appliedAt, mixed $incomingAt): bool
    {
        if (! $appliedAt || ! $incomingAt) {
            return false;
        }

        return Carbon::parse($appliedAt)->greaterThan(Carbon::parse($incomingAt));
    }

    private function currencyId(?string $code): ?int
    {
        if (! $code) {
            return null;
        }

        if (! array_key_exists($code, $this->currencyCache)) {
            $this->currencyCache[$code] = Currencies::withoutGlobalScopes()
                ->where('code', $code)
                ->orderBy('id')
                ->value('id');
        }

        return $this->currencyCache[$code];
    }
}
