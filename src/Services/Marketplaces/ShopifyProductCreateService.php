<?php

namespace NextDeveloper\Marketplace\Services\Marketplaces;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Database\Models\Currencies;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Database\Models\ProductMappings;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Services\Marketplaces\Adapters\Shopify\ShopifyGraphQL;
use NextDeveloper\Marketplace\Services\ProductImagesService;

/**
 * Creates local products on a Shopify shop, then links them so every later sync treats them as ordinary mapped
 * products.
 *
 * ShopifyLinkService only matches products that are already on the shop and the update push never creates, which left
 * "a product that exists only here" with no way onto the shop. This closes that gap, and is fenced accordingly:
 *
 *   - its own approval (api_config.product_create.approved_at), given after a reviewed dry-run;
 *   - candidates are limited to one market of the connecting account, and to products with no mapping for this shop;
 *   - a product whose SKU is already on the shop is never created again: it is reported as "exists" so it can be
 *     linked instead (a duplicate on a live catalogue has no undo);
 *   - products are created as DRAFT unless told otherwise, so nothing becomes publicly visible by accident.
 *
 * A product is only ever created when every catalog entry has a unique SKU, a name, a price and the shop's currency.
 */
class ShopifyProductCreateService
{
    public const STATUS_CREATE = 'create';

    public const STATUS_EXISTS = 'exists';

    public const STATUS_BLOCKED = 'blocked';

    private ?string $shopCurrency = null;

    private bool $shopCurrencyRead = false;

    /** @var array<int, string|null> */
    private array $currencyCodes = [];

    public function __construct(private readonly ShopifyService $service) {}

    /**
     * Local products of $marketId that have no counterpart mapped for this shop, oldest first.
     *
     * @return Collection<int, Products>
     */
    public function candidates(int $marketId, ?int $limit = null): Collection
    {
        $provider = $this->service->provider;

        $mapped = ProductMappings::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_provider_id', $provider->id)
            ->pluck('marketplace_product_id');

        $query = Products::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $marketId)
            ->where('iam_account_id', $provider->iam_account_id)
            ->where('is_active', true)
            ->whereNotIn('id', $mapped)
            ->orderBy('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /**
     * What creating this product would do, without writing anything.
     *
     * @return array{status: string, product: string, reason?: string, skus?: array<int, string>, shopify_product_id?: string}
     */
    public function plan(Products $product): array
    {
        $base = ['product' => (string) $product->name, 'product_id' => $product->id];

        if (trim((string) $product->name) === '') {
            return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'The product has no name.'];
        }

        $catalogs = $this->catalogsOf($product);

        if ($catalogs->isEmpty()) {
            return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'The product has no catalog entries, so it has no variant to create.'];
        }

        if ($catalogs->count() > 250) {
            return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'More than 250 catalog entries; Shopify products hold at most that many variants through this call.'];
        }

        $skus = [];
        $names = [];
        $shopCurrency = $this->shopCurrency();

        foreach ($catalogs as $catalog) {
            $sku = trim((string) $catalog->sku);
            $name = trim((string) $catalog->name);

            if ($sku === '') {
                return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'Catalog entry "'.$name.'" has no SKU.'];
            }

            if ($name === '') {
                return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'Catalog entry with SKU '.$sku.' has no name.'];
            }

            if ($catalog->price === null || (float) $catalog->price < 0) {
                return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'Catalog entry '.$sku.' has no valid price.'];
            }

            $currency = $this->currencyCode($catalog->common_currency_id);

            if ($shopCurrency !== null && $currency !== null && $currency !== $shopCurrency) {
                return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'Catalog entry '.$sku.' is priced in '.$currency.' but the shop sells in '.$shopCurrency.'.'];
            }

            $skus[] = $sku;
            $names[] = mb_strtolower($name);
        }

        if (count(array_unique(array_map('mb_strtolower', $skus))) !== count($skus)) {
            return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'Two catalog entries share a SKU.'];
        }

        if (count(array_unique($names)) !== count($names)) {
            return $base + ['status' => self::STATUS_BLOCKED, 'reason' => 'Two catalog entries share a name, so their variants cannot be told apart.'];
        }

        foreach ($skus as $sku) {
            $hit = $this->variantWithSku($sku);

            if ($hit !== null) {
                return $base + [
                    'status' => self::STATUS_EXISTS,
                    'reason' => 'SKU '.$sku.' is already on the shop; link it instead of creating a duplicate.',
                    'skus' => $skus,
                    'shopify_product_id' => $hit,
                ];
            }
        }

        return $base + ['status' => self::STATUS_CREATE, 'skus' => $skus];
    }

    /**
     * Create the product on the shop and link it. Gates (approval, push direction) are enforced by the adapter.
     *
     * @return array<string, mixed>
     */
    public function create(Products $product, string $shopifyStatus = 'DRAFT'): array
    {
        $lock = Cache::lock('marketplace:shopify:create:'.$this->service->provider->id.':'.$product->id, 300);

        if (! $lock->get()) {
            return ['created' => false, 'reason' => 'already being created'];
        }

        try {
            // Re-plan under the lock: another run may have created it since the candidate list was built.
            $plan = $this->plan($product);

            if ($plan['status'] !== self::STATUS_CREATE) {
                return ['created' => false, 'reason' => $plan['reason'] ?? $plan['status']];
            }

            $catalogs = $this->catalogsOf($product);
            $images = ProductImagesService::urlsFor($product);
            $adapter = $this->service->getAdapter();

            $result = $adapter->createProduct($product, $catalogs, $shopifyStatus, $images);

            return $this->link($product, $catalogs, $result['external_id'], $images) + $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Re-read the new product and map it to the local one, baselined so the next pull changes nothing.
     *
     * @param  Collection<int, ProductCatalogs>  $catalogs
     * @param  array<int, string>  $imageUrls
     * @return array<string, mixed>
     */
    private function link(Products $product, Collection $catalogs, string $externalId, array $imageUrls): array
    {
        $adapter = $this->service->getAdapter();
        $node = data_get($adapter->getClient()->query(ShopifyGraphQL::PRODUCT_BY_ID, ['id' => $externalId]), 'product');

        if (! is_array($node)) {
            // Created, but not readable yet: say so loudly. The SKU check keeps a rerun from duplicating it, and the
            // link endpoint can attach it by SKU.
            Log::error(__METHOD__.' - product created on Shopify but could not be re-read to link it', [
                'provider_id' => $this->service->provider->id,
                'product_id' => $product->id,
                'external_id' => $externalId,
            ]);

            return ['linked' => false, 'reason' => 'created but not readable; link it by SKU'];
        }

        $n = $adapter->normalizeProductData($node);
        $remoteBySku = collect($n['variants'])->keyBy(fn ($v) => mb_strtolower(trim((string) $v['sku'])));
        $applier = $this->service->applier();

        // Mark the product as locally originated BEFORE anything can apply the shop's view onto it: the pull and the
        // webhooks would otherwise move it to the connection's market, deactivate it (DRAFT) and rewrite its catalog.
        $metadata = is_array($product->metadata) ? $product->metadata : [];
        $metadata['shopify']['origin'] = 'local';
        $product->metadata = $metadata;
        $product->saveQuietly();

        $applier->linkProduct($product, $n);

        $linked = 0;

        foreach ($catalogs as $catalog) {
            $remote = $remoteBySku->get(mb_strtolower(trim((string) $catalog->sku)));

            if ($remote === null) {
                continue;
            }

            $applier->linkVariant($catalog, $remote);

            // We just wrote this exact quantity, so both sides agree on it: record it as the agreed figure.
            $args = is_array($catalog->args) ? $catalog->args : [];
            $args['shopify']['synced_quantity'] = max(0, (int) $catalog->quantity_in_inventory);
            ShopifyApplyService::stampArgs($catalog, $args);

            $linked++;
        }

        if ($imageUrls !== []) {
            // So the add-only image push does not send the same pictures again.
            $metadata = is_array($product->metadata) ? $product->metadata : [];
            $metadata['shopify']['pushed_image_urls'] = array_values(array_unique($imageUrls));
            $product->metadata = $metadata;
            $product->saveQuietly();
        }

        return ['linked' => true, 'variants_linked' => $linked, 'variants_expected' => $catalogs->count()];
    }

    /**
     * @return Collection<int, ProductCatalogs>
     */
    private function catalogsOf(Products $product): Collection
    {
        return ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_product_id', $product->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * The Shopify product id that already has a variant with exactly this SKU, if any (the search itself is fuzzy).
     */
    private function variantWithSku(string $sku): ?string
    {
        $term = 'sku:"'.addcslashes($sku, '"\\').'"';

        $edges = data_get(
            $this->service->getAdapter()->getClient()->query(ShopifyGraphQL::VARIANTS_BY_SKU, ['query' => $term]),
            'productVariants.edges',
            []
        );

        foreach ($edges as $edge) {
            $node = $edge['node'] ?? [];

            if (mb_strtolower(trim((string) ($node['sku'] ?? ''))) === mb_strtolower($sku)) {
                return (string) data_get($node, 'product.id');
            }
        }

        return null;
    }

    private function shopCurrency(): ?string
    {
        if (! $this->shopCurrencyRead) {
            $this->shopCurrency = $this->service->getAdapter()->shopCurrency();
            $this->shopCurrencyRead = true;
        }

        return $this->shopCurrency;
    }

    private function currencyCode(?int $currencyId): ?string
    {
        if ($currencyId === null) {
            return null;
        }

        if (! array_key_exists($currencyId, $this->currencyCodes)) {
            $code = Currencies::withoutGlobalScopes()->where('id', $currencyId)->value('code');
            $this->currencyCodes[$currencyId] = $code ? strtoupper((string) $code) : null;
        }

        return $this->currencyCodes[$currencyId];
    }
}
