<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Database\Models\Categories;
use NextDeveloper\Commons\Database\Models\Currencies;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Helpers\ProductCsv;
use NextDeveloper\Marketplace\Helpers\ProductSpecifications;
use NextDeveloper\Marketplace\Jobs\ImportProductsCsvJob;

/**
 * leo4#1479: products of one market from / to a CSV file (format in ProductCsv).
 *
 * Import:
 *  - every row is checked first; a row with an error is reported (line + reason) and not written, the other rows
 *    still are. Nothing of a failed row is kept: each row is written in its own transaction;
 *  - an existing product of the market is found by the id column (exports fill it), else by the plan SKU, else
 *    by the slug. on_existing = "update" (default)
 *    changes it with the cells the row fills, "skip" leaves it alone;
 *  - dry_run only reports what would happen;
 *  - files above csv_import.sync_max_rows rows run on the queue; the state is kept in the cache for a day and read
 *    back with status().
 *
 * Only the owner account of the market can import into it or export it.
 */
class ProductCsvImportService
{
    public const ON_EXISTING = ['update', 'skip'];

    public const CACHE_PREFIX = 'marketplace:products-csv-import:';

    private const CACHE_TTL_SECONDS = 86400;

    /**
     * Imports a file: inline for small files and dry runs, queued otherwise.
     *
     * @return array<string, mixed> the result, or {import_id, state: queued, total} for a queued import
     *
     * @throws NotFoundException|NotAllowedException|ValidationException
     */
    public static function import(string $marketRef, string $contents, bool $dryRun = false, string $onExisting = 'update'): array
    {
        $market = self::ownedMarket($marketRef);
        $parsed = self::parseOrFail($contents);

        if ($dryRun || count($parsed['rows']) <= self::syncMaxRows()) {
            return self::run($market, $parsed['rows'], $dryRun, $onExisting);
        }

        $importId = (string) Str::uuid();

        self::putState($importId, [
            'import_id' => $importId,
            'state' => 'queued',
            'market_id' => $market->uuid,
            'iam_account_id' => (int) UserHelper::currentAccount()->id,
            'iam_user_id' => (int) UserHelper::me()->id,
            'on_existing' => $onExisting,
            'total' => count($parsed['rows']),
            'processed' => 0,
            'result' => null,
            'error' => null,
        ]);
        Cache::put(self::CACHE_PREFIX.$importId.':rows', $parsed['rows'], self::CACHE_TTL_SECONDS);

        ImportProductsCsvJob::dispatch($importId);

        return ['import_id' => $importId, 'state' => 'queued', 'total' => count($parsed['rows'])];
    }

    /**
     * The state of a queued import of the current account.
     *
     * @return array{import_id: string, state: string, total: int, processed: int, result: ?array<string, mixed>, error: ?string}
     *
     * @throws NotFoundException
     */
    public static function status(string $importId): array
    {
        $state = Cache::get(self::CACHE_PREFIX.$importId);

        if (! is_array($state) || (int) $state['iam_account_id'] !== (int) UserHelper::currentAccount()->id) {
            throw new NotFoundException('This import cannot be found. Import results are kept for a day.');
        }

        return [
            'import_id' => $state['import_id'],
            'state' => $state['state'],
            'total' => (int) $state['total'],
            'processed' => (int) $state['processed'],
            'result' => $state['result'],
            'error' => $state['error'],
        ];
    }

    /**
     * Body of the queued job. The job has set the importing user and account.
     */
    public static function runQueued(string $importId): void
    {
        $state = Cache::get(self::CACHE_PREFIX.$importId);
        $rows = Cache::get(self::CACHE_PREFIX.$importId.':rows');

        if (! is_array($state) || ! is_array($rows)) {
            Log::warning('[Marketplace] CSV import state expired before the job ran', ['import_id' => $importId]);

            return;
        }

        self::putState($importId, array_merge($state, ['state' => 'running']));

        try {
            $market = self::ownedMarket($state['market_id']);

            $result = self::run($market, $rows, false, $state['on_existing'], function (int $processed) use ($importId, $state) {
                self::putState($importId, array_merge($state, ['state' => 'running', 'processed' => $processed]));
            });

            self::putState($importId, array_merge($state, ['state' => 'done', 'processed' => $state['total'], 'result' => $result]));
        } catch (\Throwable $e) {
            Log::error('[Marketplace] CSV import failed', ['import_id' => $importId, 'error' => $e->getMessage()]);
            self::putState($importId, array_merge($state, ['state' => 'failed', 'error' => 'The import stopped: '.$e->getMessage()]));
        } finally {
            Cache::forget(self::CACHE_PREFIX.$importId.':rows');
        }
    }

    /**
     * Same columns as the import. One row per product with its first plan; deleted products are left out,
     * archived ones are included with status "draft" (the CSV has no archived status, archiving is done by hand).
     *
     * @throws NotFoundException|NotAllowedException
     */
    public static function export(string $marketRef): string
    {
        $market = self::ownedMarket($marketRef);

        $products = self::marketProducts($market)->orderBy('id')->get();
        $productIds = $products->pluck('id')->all();

        $plans = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_product_id', $productIds ?: [0])
            ->orderBy('id')
            ->get()
            ->groupBy('marketplace_product_id')
            ->map(fn ($group) => $group->first());

        $currencies = Currencies::withoutGlobalScopes()->pluck('code', 'id');

        $categories = Categories::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('id', $products->pluck('common_category_id')->filter()->unique()->all() ?: [0])
            ->pluck('name', 'id');

        $images = ProductImagesService::urlsByProduct($productIds, (int) $market->iam_account_id);

        $rows = $products->map(function (Products $product) use ($plans, $currencies, $categories, $images) {
            $plan = $plans[$product->id] ?? null;
            $stock = $plan ? (int) $plan->quantity_in_inventory : null;

            return [
                'id' => $product->uuid,
                'name' => $product->name,
                'sku' => $plan?->sku,
                'slug' => $product->slug,
                'description' => $product->description,
                'category' => $categories[$product->common_category_id] ?? '',
                'price' => $plan && $plan->price !== null ? self::formatPrice($plan->price) : '',
                'currency' => $plan ? ($currencies[$plan->common_currency_id] ?? '') : '',
                'stock' => $stock === null || $stock < 0 ? '' : (string) $stock,
                'stock_status' => $plan?->stock_status,
                'specifications' => ProductSpecifications::toText($plan?->specifications),
                'status' => $product->is_active && ! $product->archived_at ? 'published' : 'draft',
                'public' => $product->is_public ? 'yes' : 'no',
                'image_urls' => implode(ProductCsv::IMAGE_SEPARATOR, $images[$product->id] ?? []),
            ];
        });

        return ProductCsv::toCsv($rows->all());
    }

    /**
     * Checks every row against the file and the market, then (unless a dry run) writes the valid ones.
     *
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @param  (callable(int): void)|null  $progress  called with the number of rows done, every 25 rows
     * @return array{dry_run: bool, on_existing: string, total: int, created: int, updated: int, skipped: int, failed: int, rows: list<array<string, mixed>>}
     */
    public static function run(Markets $market, array $rows, bool $dryRun, string $onExisting = 'update', ?callable $progress = null): array
    {
        if (! in_array($onExisting, self::ON_EXISTING, true)) {
            $onExisting = 'update';
        }

        $checked = array_map(fn (array $row) => ['line' => $row['line']] + ProductCsv::validateRow($row['values']), $rows);

        foreach (ProductCsv::duplicateKeys($checked) as $line => $error) {
            foreach ($checked as $i => $row) {
                if ($row['line'] === $line) {
                    $checked[$i]['errors'][] = $error;
                }
            }
        }

        $context = self::context($market, $checked);

        $result = [
            'dry_run' => $dryRun,
            'on_existing' => $onExisting,
            'total' => count($checked),
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'rows' => [],
        ];

        foreach ($checked as $index => $row) {
            $plan = self::planRow($row, $context, $onExisting);

            if ($plan['status'] !== 'error' && $plan['status'] !== 'skip' && ! $dryRun) {
                try {
                    $plan['product_id'] = self::write($market, $plan, $context);
                } catch (\Throwable $e) {
                    $plan['status'] = 'error';
                    $plan['errors'][] = self::messageOf($e);
                }
            }

            $result[match ($plan['status']) {
                'create' => 'created',
                'update' => 'updated',
                'skip' => 'skipped',
                default => 'failed',
            }]++;

            $result['rows'][] = [
                'line' => $row['line'],
                'name' => $row['data']['name'] ?? null,
                'sku' => $row['data']['sku'] ?? null,
                'status' => $plan['status'],
                'product_id' => $plan['product_id'],
                'errors' => $plan['errors'],
            ];

            if ($progress && ($index + 1) % 25 === 0) {
                $progress($index + 1);
            }
        }

        return $result;
    }

    /**
     * Everything the rows refer to, looked up once: currencies, categories, the market's products by SKU and slug,
     * their first plan, and which already have an image.
     *
     * @param  list<array{line: int, data: array<string, mixed>, errors: list<string>}>  $rows
     * @return array<string, mixed>
     */
    private static function context(Markets $market, array $rows): array
    {
        $codes = array_values(array_unique(array_filter(array_map(fn ($r) => $r['data']['currency'] ?? null, $rows))));
        $currencies = $codes
            ? Currencies::withoutGlobalScopes()->whereIn(DB::raw('upper(code)'), $codes)->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [strtoupper($code) => (int) $id])->all()
            : [];

        $wantedCategories = array_values(array_unique(array_filter(array_map(fn ($r) => isset($r['data']['category']) ? mb_strtolower($r['data']['category']) : null, $rows))));
        $categories = [];
        if ($wantedCategories) {
            //  Through Categories' AuthorizationScope on purpose: a category the seller cannot use is "not found",
            //  the same rule as the product form (ProductsService::resolveCategory).
            Categories::withoutGlobalScope(LimitScope::class)
                ->where(fn ($q) => $q->whereIn(DB::raw('lower(name)'), $wantedCategories)->orWhereIn(DB::raw('lower(slug)'), $wantedCategories))
                ->orderBy('id')
                ->get(['id', 'uuid', 'name', 'slug'])
                ->each(function ($category) use (&$categories) {
                    foreach ([$category->slug, $category->name] as $key) {
                        if ($key !== null && ! isset($categories[mb_strtolower($key)])) {
                            $categories[mb_strtolower($key)] = (string) $category->uuid;
                        }
                    }
                });
        }

        $products = self::marketProducts($market)->get(['id', 'uuid', 'slug', 'is_public']);
        $productIds = $products->pluck('id')->all();

        $plans = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('marketplace_product_id', $productIds ?: [0])
            ->orderBy('id')
            ->get(['id', 'uuid', 'sku', 'marketplace_product_id']);

        $productsBySku = [];
        foreach ($plans as $plan) {
            $sku = mb_strtolower(trim((string) $plan->sku));
            if ($sku !== '') {
                $productsBySku[$sku][(int) $plan->marketplace_product_id] = (string) $plan->uuid;
            }
        }

        return [
            'currencies' => $currencies,
            'market_currency_id' => $market->common_currency_id ? (int) $market->common_currency_id : null,
            'categories' => $categories,
            'products' => $products->keyBy('id'),
            'products_by_uuid' => $products->mapWithKeys(fn ($p) => [strtolower((string) $p->uuid) => (int) $p->id])->all(),
            'products_by_slug' => $products->filter(fn ($p) => $p->slug)->mapWithKeys(fn ($p) => [mb_strtolower($p->slug) => (int) $p->id])->all(),
            'products_by_sku' => $productsBySku,
            'first_plan' => $plans->groupBy('marketplace_product_id')->map(fn ($g) => (string) $g->first()->uuid)->all(),
            'with_images' => array_flip(ProductImagesService::productIdsWithImages($productIds, (int) $market->iam_account_id)),
        ];
    }

    /**
     * What a checked row will do: create, update, skip or error, and with which values. Needs no database, given
     * the context (public so it can be tested alone).
     *
     * @param  array{line: int, data: array<string, mixed>, errors: list<string>}  $row
     * @param  array<string, mixed>  $context
     * @return array{status: string, errors: list<string>, product_id: ?string, product: ?int, plan: ?string, data: array<string, mixed>, category_id: ?string, currency_id: ?int}
     */
    public static function planRow(array $row, array $context, string $onExisting): array
    {
        $data = $row['data'];
        $errors = $row['errors'];

        $productId = null;
        $planUuid = null;

        if (isset($data['id'])) {
            $productId = $context['products_by_uuid'][$data['id']] ?? null;
            if ($productId === null) {
                $errors[] = 'id: "'.$data['id'].'" is not a product of this market. Leave it empty to create a new product.';
            }
        }

        if (isset($data['sku'])) {
            $matches = $context['products_by_sku'][mb_strtolower($data['sku'])] ?? [];
            if (isset($data['id'])) {
                //  The id decides; the SKU only has to point to the same product's plan, or be new.
                if ($productId !== null && isset($matches[$productId])) {
                    $planUuid = $matches[$productId];
                } elseif ($productId !== null && $matches) {
                    $errors[] = 'sku: "'.$data['sku'].'" belongs to another product of this market.';
                }
            } elseif (count($matches) > 1) {
                $errors[] = 'sku: "'.$data['sku'].'" is used by more than one product in this market. Fix the duplicates on the products page first.';
            } elseif ($matches) {
                $productId = (int) array_key_first($matches);
                $planUuid = $matches[$productId];
            }
        }

        if (isset($data['slug'])) {
            $bySlug = $context['products_by_slug'][$data['slug']] ?? null;
            if ($productId !== null && $bySlug !== null && $bySlug !== $productId) {
                $errors[] = 'slug: "'.$data['slug'].'" belongs to another product of this market.';
            } elseif ($productId === null) {
                $productId = $bySlug;
            }
        }

        $planUuid ??= $productId !== null ? ($context['first_plan'][$productId] ?? null) : null;

        $categoryId = null;
        if (isset($data['category'])) {
            $categoryId = $context['categories'][mb_strtolower($data['category'])] ?? null;
            if ($categoryId === null) {
                $errors[] = 'category: "'.$data['category'].'" cannot be found or you are not allowed to use it.';
            }
        }

        $currencyId = null;
        if (isset($data['currency'])) {
            $currencyId = $context['currencies'][$data['currency']] ?? null;
            if ($currencyId === null) {
                $errors[] = 'currency: "'.$data['currency'].'" is not a known currency.';
            }
        }

        $priceRejected = (bool) array_filter($errors, fn ($e) => str_starts_with($e, 'price:'));

        if (! $priceRejected && $productId === null && ! isset($data['price']) && (isset($data['stock']) || isset($data['stock_status']) || isset($data['sku']) || isset($data['specifications']))) {
            $errors[] = 'price: needed to create the plan that holds the SKU, stock and specifications.';
        }

        if (! $priceRejected && $productId !== null && $planUuid === null && ! isset($data['price']) && (isset($data['stock']) || isset($data['stock_status']) || isset($data['specifications']))) {
            $errors[] = 'price: this product has no plan yet; give a price to create one for the stock and specifications.';
        }

        if (($data['public'] ?? false) === true && empty($data['image_urls'])
            && ($productId === null || ! isset($context['with_images'][$productId]))) {
            $errors[] = 'public: a product needs at least one image before it can be public. Add image_urls or set public to no.';
        }

        $existing = $productId !== null ? $context['products'][$productId] : null;

        $status = match (true) {
            (bool) $errors => 'error',
            $existing === null => 'create',
            $onExisting === 'skip' => 'skip',
            default => 'update',
        };

        return [
            'status' => $status,
            'errors' => $errors,
            'product_id' => $existing?->uuid,
            'product' => $productId,
            'plan' => $planUuid,
            'data' => $data,
            'category_id' => $categoryId,
            'currency_id' => $currencyId,
        ];
    }

    /**
     * Writes one planned row in its own transaction. Returns the product's uuid.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $context
     */
    private static function write(Markets $market, array $plan, array $context): string
    {
        $data = $plan['data'];

        return DB::transaction(function () use ($market, $plan, $data, $context) {
            $attributes = array_filter([
                'name' => $data['name'] ?? null,
                'description' => $data['description'] ?? null,
                'slug' => $data['slug'] ?? null,
                'common_category_id' => $plan['category_id'],
            ], fn ($v) => $v !== null);

            if (isset($data['status'])) {
                $attributes['is_active'] = $data['status'] === 'published';
            }

            if ($plan['status'] === 'create') {
                $product = ProductsService::create($attributes + [
                    'marketplace_market_id' => (int) $market->id,
                    'is_active' => false,
                    'is_public' => false,
                ]);
            } else {
                $product = ProductsService::update($plan['product_id'], $attributes);
            }

            $planUuid = $plan['plan'];
            $planAttributes = array_filter([
                'price' => $data['price'] ?? null,
                'sku' => $data['sku'] ?? null,
                'common_currency_id' => $plan['currency_id'],
                'stock_status' => $data['stock_status'] ?? null,
                'specifications' => $data['specifications'] ?? null,
            ], fn ($v) => $v !== null);

            if ($planUuid !== null) {
                if ($planAttributes) {
                    ProductCatalogsService::update($planUuid, $planAttributes);
                }
            } elseif (isset($data['price'])) {
                $planUuid = ProductCatalogsService::create($planAttributes + [
                    'name' => $product->name,
                    'common_currency_id' => $plan['currency_id'] ?? $context['market_currency_id'],
                    'marketplace_product_id' => (int) $product->id,
                    'iam_account_id' => (int) $product->iam_account_id,
                    'iam_user_id' => (int) $product->iam_user_id,
                ])->uuid;
            }

            if ($planUuid !== null && isset($data['stock'])) {
                self::setStock($planUuid, (int) $data['stock']);
            }

            foreach ($data['image_urls'] ?? [] as $url) {
                ProductImagesService::addFromUrl($product->uuid, $url);
            }

            if (isset($data['public']) && (bool) $product->is_public !== $data['public']) {
                ProductsService::update($product->uuid, ['is_public' => $data['public']]);
            }

            CacheHelper::deleteKeys(Products::class, $product->uuid);

            return (string) $product->uuid;
        });
    }

    /**
     * Brings the plan's stock to the given count with one "adjustment" movement, so the stock history explains it.
     */
    private static function setStock(string $planUuid, int $stock): void
    {
        $plan = ProductCatalogs::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('uuid', $planUuid)
            ->lockForUpdate()
            ->first();

        $current = (int) $plan->quantity_in_inventory;
        $delta = $stock - max(0, $current);

        if ($delta === 0) {
            if ($current < 0) {
                $plan->update(['quantity_in_inventory' => $stock]);
            }

            return;
        }

        StockMovementsService::applyToPlan($plan, 'adjustment', $delta, ['notes' => 'CSV import']);
    }

    /**
     * Products of the market, archived included, deleted ones left out.
     */
    private static function marketProducts(Markets $market)
    {
        return Products::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('marketplace_market_id', $market->id);
    }

    /**
     * @throws NotFoundException|NotAllowedException
     */
    private static function ownedMarket(string $marketRef): Markets
    {
        $market = Markets::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('uuid', $marketRef)
            ->first();

        if (! $market) {
            throw new NotFoundException('Market not found.');
        }

        if ((int) $market->iam_account_id !== (int) UserHelper::currentAccount()?->id) {
            throw new NotAllowedException('Only the owner of a market can import or export its products.');
        }

        return $market;
    }

    /**
     * @return array{columns: list<string>, rows: list<array{line: int, values: array<string, string>}>}
     *
     * @throws ValidationException
     */
    private static function parseOrFail(string $contents): array
    {
        try {
            return ProductCsv::parse($contents);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
    }

    private static function messageOf(\Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return implode(' ', array_merge(...array_values($e->errors())));
        }

        if ($e instanceof HttpResponseException) {
            $body = $e->getResponse()->getData(true);
            $errors = data_get($body, 'errors');

            return is_array($errors)
                ? implode(' ', array_map(fn ($v) => is_array($v) ? implode(' ', $v) : (string) $v, $errors))
                : (string) data_get($body, 'message', 'Rejected.');
        }

        if ($e instanceof NotAllowedException || $e instanceof NotFoundException) {
            return $e->getMessage();
        }

        //  Database and other internal errors are logged, not shown: they can carry SQL and values of other rows.
        Log::warning('[Marketplace] CSV import row failed', ['error' => $e->getMessage()]);

        return 'The row could not be saved. Check its values and try again; if it keeps failing, contact support.';
    }

    private static function formatPrice(mixed $price): string
    {
        $formatted = rtrim(rtrim(number_format((float) $price, 4, '.', ''), '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }

    private static function syncMaxRows(): int
    {
        return max(1, (int) config('marketplace.csv_import.sync_max_rows', 100));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function putState(string $importId, array $state): void
    {
        Cache::put(self::CACHE_PREFIX.$importId, $state, self::CACHE_TTL_SECONDS);
    }
}
