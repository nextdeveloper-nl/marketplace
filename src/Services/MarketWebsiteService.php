<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Database\Models\Currencies;
use NextDeveloper\Commons\Database\Models\Media;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Helpers\MarketAccess;
use NextDeveloper\Marketplace\Helpers\MarketWebsite;
use NextDeveloper\Marketplace\Helpers\ProductIndustries;

/**
 * leo4#1480: connects a market to the seller's website. The seller sets the website address in the panel and gets
 * a public key; the website then reads the market's published products (prices and stock included) through the
 * public website endpoints, as JSON, as an XML product feed, or through the embeddable widget.
 *
 * The public side finds a market ONLY by its key, never by id or uuid, so one market's key never reaches another
 * market's products. Read-only: orders on the website do not come back here (yet).
 */
class MarketWebsiteService
{
    /**
     * Products per XML feed page. A market with more products has more pages (?page=2, ...).
     */
    public const FEED_PAGE_SIZE = 5000;

    /**
     * Products loaded at a time while a feed page is built, to keep memory flat.
     */
    private const FEED_CHUNK = 500;

    /**
     * Product columns the website sees; the long texts (content, eula, support, ...) are never loaded.
     *
     * @var list<string>
     */
    private const PRODUCT_COLUMNS = ['id', 'uuid', 'slug', 'name', 'description', 'sales_pitch', 'highlights', 'product_type', 'updated_at', 'demo_booking_url', 'industries'];

    /**
     * The website connection of a market of the current account, with the ready-to-copy addresses.
     *
     * @return array<string, mixed>
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function connection(string $ref): array
    {
        return self::present(self::ownedMarket($ref, 'read'));
    }

    /**
     * Connects the market to the website, or changes the connection. Keeps the key when there is one already, so
     * the snippets on the website keep working.
     *
     * @param  array<int, string>  $extraOrigins
     * @return array<string, mixed>
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function connect(string $ref, string $websiteUrl, ?string $productUrlTemplate, array $extraOrigins): array
    {
        $market = self::ownedMarket($ref, 'update');

        $origins = [];

        foreach ($extraOrigins as $url) {
            $origin = MarketWebsite::originOf($url);

            if ($origin !== null && ! in_array($origin, $origins, true)) {
                $origins[] = $origin;
            }
        }

        self::write($market, [
            'website_url' => rtrim(trim($websiteUrl), '/'),
            'website_product_url' => $productUrlTemplate !== null && trim($productUrlTemplate) !== '' ? trim($productUrlTemplate) : null,
            'website_allowed_origins' => json_encode(array_slice($origins, 0, MarketWebsite::MAX_EXTRA_ORIGINS)),
            'website_key' => $market->website_key ?: MarketWebsite::generateKey(),
            'website_connected_at' => $market->website_connected_at ?: Carbon::now(),
        ]);

        return self::present($market->refresh());
    }

    /**
     * A new key; the old one stops working at once (the website snippets have to be updated).
     *
     * @return array<string, mixed>
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function rotateKey(string $ref): array
    {
        $market = self::ownedMarket($ref, 'update');

        if (! $market->website_key) {
            throw new NotAllowedException('Connect the market to a website first.');
        }

        self::write($market, ['website_key' => MarketWebsite::generateKey()]);

        return self::present($market->refresh());
    }

    /**
     * Disconnects the website: the key stops working and the settings are cleared.
     *
     * @return array<string, mixed>
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function disconnect(string $ref): array
    {
        $market = self::ownedMarket($ref, 'update');

        self::write($market, [
            'website_url' => null,
            'website_product_url' => null,
            'website_allowed_origins' => null,
            'website_key' => null,
            'website_connected_at' => null,
        ]);

        return self::present($market->refresh());
    }

    /**
     * The market a public key belongs to; null for a malformed, unknown or revoked key, or an inactive market.
     */
    public static function marketForKey(mixed $key): ?Markets
    {
        if (! MarketWebsite::isWellFormedKey($key)) {
            return null;
        }

        $market = Markets::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('website_key', $key)
            ->first();

        if (! $market || $market->is_active === false) {
            return null;
        }

        return $market;
    }

    /**
     * Whether a browser on the given origin may call the website endpoints of the market.
     */
    public static function allowsOrigin(Markets $market, ?string $requestOrigin): bool
    {
        return MarketWebsite::allowsOrigin(
            MarketWebsite::allowedOrigins($market->website_url, self::extraOrigins($market)),
            $requestOrigin
        );
    }

    /**
     * One page of the market's published products, for the website.
     *
     * @return array{market: array<string, mixed>, data: list<array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public static function products(Markets $market, int $page, int $perPage, ?string $search = null): array
    {
        $page = max(1, $page);
        $search = $search !== null ? mb_substr(trim($search), 0, 100) : null;

        return Cache::remember(
            self::cacheKey($market, "products:$page:$perPage:".md5((string) $search)),
            self::cacheSeconds(),
            function () use ($market, $page, $perPage, $search) {
                $query = self::publishedProducts($market);

                if ($search !== null && $search !== '') {
                    $query->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
                }

                $total = (clone $query)->count();

                $products = $query->select(self::PRODUCT_COLUMNS)
                    ->orderBy('name')
                    ->orderBy('id')
                    ->forPage($page, $perPage)
                    ->get();

                return [
                    'market' => self::publicMarket($market),
                    'data' => self::productPayloads($market, $products),
                    'meta' => [
                        'page' => $page,
                        'per_page' => $perPage,
                        'total' => $total,
                        'last_page' => max(1, (int) ceil($total / $perPage)),
                    ],
                ];
            }
        );
    }

    /**
     * One published product of the market by id (uuid) or slug; null when the market has no such published product.
     *
     * @return array<string, mixed>|null
     */
    public static function product(Markets $market, string $ref): ?array
    {
        return Cache::remember(
            self::cacheKey($market, 'product:'.md5($ref)),
            self::cacheSeconds(),
            function () use ($market, $ref) {
                $product = self::publishedProducts($market)
                    ->select(self::PRODUCT_COLUMNS)
                    ->where(Str::isUuid($ref) ? 'uuid' : 'slug', $ref)
                    ->first();

                return $product ? self::productPayloads($market, collect([$product]))[0] : null;
            }
        );
    }

    /**
     * The market's published products as an RSS 2.0 product feed (Google Merchant Center fields): one item per
     * plan, grouped by product. Paged by FEED_PAGE_SIZE products.
     */
    public static function feedXml(Markets $market, int $page = 1): string
    {
        $page = max(1, $page);

        return Cache::remember(self::cacheKey($market, "feed:$page"), self::cacheSeconds('feed_cache_seconds', 900), function () use ($market, $page) {
            $xml = new \XMLWriter;
            $xml->openMemory();
            $xml->startDocument('1.0', 'UTF-8');
            $xml->startElement('rss');
            $xml->writeAttribute('version', '2.0');
            $xml->writeAttribute('xmlns:g', 'http://base.google.com/ns/1.0');
            $xml->startElement('channel');
            $xml->writeElement('title', (string) $market->name);
            $xml->writeElement('link', (string) $market->website_url);
            $xml->writeElement('description', (string) ($market->description ?: $market->name));

            $first = ($page - 1) * self::FEED_PAGE_SIZE;

            for ($offset = 0; $offset < self::FEED_PAGE_SIZE; $offset += self::FEED_CHUNK) {
                $products = self::publishedProducts($market)
                    ->select(self::PRODUCT_COLUMNS)
                    ->orderBy('name')
                    ->orderBy('id')
                    ->skip($first + $offset)
                    ->take(min(self::FEED_CHUNK, self::FEED_PAGE_SIZE - $offset))
                    ->get();

                foreach (self::productPayloads($market, $products) as $product) {
                    self::writeFeedItems($xml, $product);
                }

                if ($products->count() < self::FEED_CHUNK) {
                    break;
                }
            }

            $xml->endElement();
            $xml->endElement();
            $xml->endDocument();

            return $xml->outputMemory();
        });
    }

    /**
     * One feed item per priced plan of the product.
     *
     * @param  array<string, mixed>  $product
     */
    private static function writeFeedItems(\XMLWriter $xml, array $product): void
    {
        foreach ($product['plans'] as $plan) {
            if ($plan['price'] === null) {
                continue;
            }

            $xml->startElement('item');
            $xml->writeElement('g:id', $plan['sku'] ?: $plan['id']);
            $xml->writeElement('g:item_group_id', $product['id']);
            $xml->writeElement('g:title', trim($product['name'].(count($product['plans']) > 1 && $plan['name'] ? ' - '.$plan['name'] : '')));
            $xml->writeElement('g:description', strip_tags((string) ($product['description'] ?? '')));

            if ($product['url']) {
                $xml->writeElement('g:link', $product['url']);
            }

            if ($product['image']) {
                $xml->writeElement('g:image_link', $product['image']);
            }

            foreach (array_slice($product['images'], 1, 10) as $image) {
                $xml->writeElement('g:additional_image_link', $image);
            }

            $xml->writeElement('g:availability', self::feedAvailability($plan));
            $xml->writeElement('g:price', $plan['price'].($plan['currency'] ? ' '.$plan['currency'] : ''));

            if ($plan['sku']) {
                $xml->writeElement('g:mpn', $plan['sku']);
            }

            $xml->writeElement('g:condition', 'new');
            $xml->endElement();
        }
    }

    /**
     * The embeddable widget script. It reads its key from its own address, so it is the same file for every market.
     */
    public static function widgetScript(): string
    {
        return (string) file_get_contents(__DIR__.'/../../resources/js/market-website-widget.js');
    }

    /**
     * Base address of the public website endpoints.
     */
    public static function publicBaseUrl(): string
    {
        $configured = config('marketplace.website.public_url');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }

        return rtrim((string) config('app.url'), '/').'/public/marketplace/website';
    }

    /**
     * Published = what the market's own storefront shows: active, public, not archived, not hidden and not in
     * maintenance.
     */
    private static function publishedProducts(Markets $market)
    {
        return Products::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $market->id)
            ->where('is_active', true)
            ->where('is_public', true)
            ->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('is_invisible')->orWhere('is_invisible', false))
            ->where(fn ($q) => $q->whereNull('is_in_maintenance')->orWhere('is_in_maintenance', false));
    }

    /**
     * Product payloads with their public plans and images, loaded in three queries for the whole page.
     *
     * @param  Collection<int, Products>  $products
     * @return list<array<string, mixed>>
     */
    private static function productPayloads(Markets $market, Collection $products): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $productIds = $products->pluck('id')->all();

        $plans = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_product_id', $productIds)
            ->where('is_public', true)
            ->orderBy('price')
            ->orderBy('id')
            ->get()
            ->groupBy('marketplace_product_id');

        $currencyIds = $plans->flatten()->pluck('common_currency_id')->filter()->unique()->values()->all();

        $currencies = $currencyIds
            ? Currencies::withoutGlobalScopes()->whereIn('id', $currencyIds)->pluck('code', 'id')
            : collect();

        $images = Media::withoutGlobalScopes()
            ->where('object_type', Products::class)
            ->whereIn('object_id', $productIds)
            ->where('iam_account_id', $market->iam_account_id)
            ->where('collection_name', ProductImagesService::COLLECTION)
            ->whereNull('deleted_at')
            ->whereNotNull('cdn_url')
            ->orderBy('order_column')
            ->orderBy('id')
            ->get(['object_id', 'cdn_url', 'custom_properties'])
            ->groupBy('object_id');

        // leo4#1586: industry names, one query for the page.
        $industries = ProductIndustries::presentMany($products->mapWithKeys(fn ($product) => [$product->id => $product->industries])->all());
        // Videos and PUBLIC downloads only (leo4#1583); private downloads never leave the platform.
        $media = ProductMediaService::websitePayloads($products, (int) $market->iam_account_id);

        $payloads = [];

        foreach ($products as $product) {
            $planPayloads = [];

            foreach ($plans->get($product->id, collect()) as $plan) {
                $planPayloads[] = MarketWebsite::planPayload([
                    'uuid' => $plan->uuid,
                    'name' => $plan->name,
                    'sku' => $plan->sku,
                    'price' => $plan->price,
                    'currency' => $currencies[$plan->common_currency_id] ?? null,
                    'offering_type' => $plan->offering_type,
                    'billing_period' => $plan->billing_period,
                    'stock_status' => $plan->stock_status,
                    'quantity_in_inventory' => $plan->quantity_in_inventory,
                    'expected_arrival_at' => $plan->expected_arrival_at?->toIso8601String(),
                    'specifications' => $plan->specifications,
                ]);
            }

            $productImages = $images->get($product->id, collect());
            $cover = $productImages->first(fn ($m) => (bool) data_get($m->custom_properties, 'is_cover')) ?? $productImages->first();
            $imageUrls = $productImages->pluck('cdn_url')->all();

            if ($cover) {
                $imageUrls = array_values(array_unique(array_merge([$cover->cdn_url], $imageUrls)));
            }

            $payloads[] = [
                'id' => $product->uuid,
                'slug' => $product->slug,
                'name' => $product->name,
                'description' => $product->description,
                'sales_pitch' => $product->sales_pitch,
                'highlights' => $product->highlights,
                'product_type' => $product->product_type,
                'url' => MarketWebsite::productLink($market->website_url, $market->website_product_url, $product->slug, (string) $product->uuid),
                'image' => $cover?->cdn_url,
                'images' => $imageUrls,
                'videos' => $media[$product->id]['videos'] ?? [],
                'downloads' => $media[$product->id]['downloads'] ?? [],
                'starting_price' => MarketWebsite::startingPrice($planPayloads),
                'in_stock' => collect($planPayloads)->contains(fn ($plan) => $plan['in_stock']),
                'plans' => $planPayloads,
                'demo_booking_url' => $product->demo_booking_url,
                'industries' => array_column($industries[$product->id] ?? [], 'name'),
                'updated_at' => $product->updated_at?->toIso8601String(),
            ];
        }

        return $payloads;
    }

    /**
     * @param  array{stock_status: string, in_stock: bool}  $plan
     */
    private static function feedAvailability(array $plan): string
    {
        if ($plan['in_stock']) {
            return 'in_stock';
        }

        return in_array($plan['stock_status'], ['in_transit', 'at_customs', 'on_order'], true) ? 'backorder' : 'out_of_stock';
    }

    /**
     * @return array{name: ?string, website_url: ?string}
     */
    private static function publicMarket(Markets $market): array
    {
        return ['name' => $market->name, 'website_url' => $market->website_url];
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(Markets $market): array
    {
        $key = $market->website_key;
        $base = self::publicBaseUrl();

        return [
            'is_connected' => (bool) $key,
            'website_url' => $market->website_url,
            'product_url_template' => $market->website_product_url,
            'allowed_origins' => self::extraOrigins($market),
            'key' => $key,
            'connected_at' => $market->website_connected_at ? Carbon::parse($market->website_connected_at)->toIso8601String() : null,
            'endpoints' => $key ? [
                'products' => "$base/$key/products",
                'product' => "$base/$key/products/{id}",
                'feed_xml' => "$base/$key/feed.xml",
                'widget' => "$base/$key/widget.js",
            ] : null,
        ];
    }

    /**
     * @return list<string>
     */
    private static function extraOrigins(Markets $market): array
    {
        $origins = $market->website_allowed_origins;

        if (is_string($origins)) {
            $origins = json_decode($origins, true);
        }

        return is_array($origins) ? array_values(array_filter($origins, 'is_string')) : [];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function write(Markets $market, array $values): void
    {
        Markets::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('id', $market->id)
            ->update($values);
    }

    private static function cacheKey(Markets $market, string $suffix): string
    {
        return 'marketplace:website:'.$market->id.':'.$market->website_key.':'.$suffix;
    }

    private static function cacheSeconds(string $setting = 'cache_seconds', int $default = 60): int
    {
        return max(0, (int) config('marketplace.website.'.$setting, $default));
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

        if (! MarketAccess::allows($market, $operation)) {
            throw new NotAllowedException('You are not allowed to change this market.');
        }

        return $market;
    }
}
