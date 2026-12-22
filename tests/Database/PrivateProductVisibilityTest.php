<?php

namespace NextDeveloper\Marketplace\Tests\Database;

use Illuminate\Container\Container;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\IAM\Database\Models\Accounts;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Authorization\Roles\MarketplaceAdminRole;
use NextDeveloper\Marketplace\Authorization\Roles\MarketplaceRestaurantChefRole;
use NextDeveloper\Marketplace\Authorization\Roles\MarketplaceRestaurantWaiterRole;
use NextDeveloper\Marketplace\Authorization\Roles\MarketplaceSuccessManagerRole;
use NextDeveloper\Marketplace\Authorization\Roles\MarketplaceUserRole;
use NextDeveloper\Marketplace\Authorization\Roles\MarketplaceVendorRole;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogMappings;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogsPerspective;
use NextDeveloper\Marketplace\Database\Models\ProductMappings;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\ProductsPerspective;
use PHPUnit\Framework\TestCase;

/**
 * Who sees a product (and its plans) whose own `is_public` is off, through the real models, views and
 * AuthorizationScope. Also who sees the store links (mappings) of products and plans.
 *
 * Needs a throwaway Postgres on this machine, and is skipped without one. It never reads the application's .env:
 *
 *   docker run -d --rm -e POSTGRES_PASSWORD=test -p 127.0.0.1:55432:5432 postgres:16
 *   MARKETPLACE_TEST_PG_PORT=55432 MARKETPLACE_TEST_PG_PASSWORD=test phpunit tests/Database/PrivateProductVisibilityTest.php
 */
class PrivateProductVisibilityTest extends TestCase
{
    private const SELLER = 1;

    private const BUYER = 2;

    /** Another user of the seller's account, who created none of the products. */
    private const COLLEAGUE = 3;

    private string $schema;

    protected function setUp(): void
    {
        $port = getenv('MARKETPLACE_TEST_PG_PORT');

        if (! $port) {
            $this->markTestSkipped('Set MARKETPLACE_TEST_PG_PORT to a throwaway local Postgres to run this test.');
        }

        $this->schema = 'visibility_'.bin2hex(random_bytes(4));

        $this->bootContainer((int) $port, (string) getenv('MARKETPLACE_TEST_PG_PASSWORD'));
        $this->createSchema();
        $this->seed();
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            DB::statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            DB::disconnect();
            Model::clearBootedModels();
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
            Container::setInstance(null);
        }
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function accountRoles(): array
    {
        return [
            'marketplace-user' => [MarketplaceUserRole::class],
            'marketplace-vendor' => [MarketplaceVendorRole::class],
            'marketplace-success-manager' => [MarketplaceSuccessManagerRole::class],
            'restaurant chef' => [MarketplaceRestaurantChefRole::class],
            'restaurant waiter' => [MarketplaceRestaurantWaiterRole::class],
        ];
    }

    /**
     * @dataProvider accountRoles
     */
    public function test_another_account_sees_only_public_products(string $role): void
    {
        $this->actAs(self::BUYER, self::BUYER, $role);

        $expected = ['public', 'buyer-draft'];

        $this->assertNames($expected, Products::class);
        $this->assertNames($expected, ProductsPerspective::class);
    }

    /**
     * @dataProvider accountRoles
     */
    public function test_another_account_sees_no_plan_of_a_private_product(string $role): void
    {
        $this->actAs(self::BUYER, self::BUYER, $role);

        //  A plan is public by default, so its own flag says nothing about the product it belongs to.
        $expected = ['public plan', 'private market plan', 'buyer-draft plan'];

        $this->assertNames($expected, ProductCatalogs::class);
        $this->assertNames($expected, ProductCatalogsPerspective::class);
    }

    /**
     * @dataProvider accountRoles
     */
    public function test_another_account_cannot_open_a_private_product_by_reference(string $role): void
    {
        $this->actAs(self::BUYER, self::BUYER, $role);

        $this->assertNull(Products::findByRef($this->uuid('marketplace_products', 'private')));
        $this->assertNull(ProductsPerspective::findByRef($this->uuid('marketplace_products', 'private')));
        $this->assertNull(ProductCatalogs::findByRef($this->uuid('marketplace_product_catalogs', 'private plan')));
        $this->assertNotNull(Products::findByRef($this->uuid('marketplace_products', 'public')));
    }

    /**
     * @dataProvider accountRoles
     */
    public function test_a_caller_filter_cannot_widen_the_scope(string $role): void
    {
        $this->actAs(self::BUYER, self::BUYER, $role);

        $this->assertSame([], Products::where('is_public', false)->where('iam_account_id', self::SELLER)->pluck('name')->all());
        $this->assertSame([], Products::where('name', 'nothing')->orWhere('name', 'private')->pluck('name')->all());
    }

    /**
     * @dataProvider accountRoles
     */
    public function test_the_owner_keeps_every_product_and_plan(string $role): void
    {
        $this->actAs(self::SELLER, self::SELLER, $role);

        $products = ['public', 'private', 'public inactive', 'private market', 'unset'];
        $plans = ['public plan', 'private plan', 'hidden plan', 'private market plan', 'unset plan'];

        $this->assertNames($products, Products::class);
        $this->assertNames($products, ProductsPerspective::class);
        $this->assertNames($plans, ProductCatalogs::class);
        $this->assertNames($plans, ProductCatalogsPerspective::class);
    }

    public function test_a_colleague_in_the_owning_account_keeps_access(): void
    {
        $this->actAs(self::COLLEAGUE, self::SELLER, MarketplaceUserRole::class);

        $this->assertNotNull(Products::findByRef($this->uuid('marketplace_products', 'private')));
        $this->assertNotNull(ProductCatalogs::findByRef($this->uuid('marketplace_product_catalogs', 'private plan')));
    }

    public function test_the_marketplace_admin_keeps_everything(): void
    {
        $this->actAs(self::BUYER, self::BUYER, MarketplaceAdminRole::class);

        foreach ([Products::class => 6, ProductsPerspective::class => 6, ProductCatalogs::class => 6, ProductCatalogsPerspective::class => 6] as $model => $count) {
            $this->assertCount($count, $model::query()->get(), $model);
        }
    }

    /**
     * LimitScope caps every unbounded model query at 20 rows, also one used as a subquery.
     *
     * @dataProvider accountRoles
     */
    public function test_plans_are_found_when_there_are_more_public_products_than_the_row_cap(string $role): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->plan($this->product("bulk $i", self::SELLER, 1, true), "bulk $i plan", self::SELLER);
        }

        $this->actAs(self::BUYER, self::BUYER, $role);

        $this->assertSame(30, ProductCatalogs::where('name', 'like', 'bulk%')->count());
        $this->assertSame(30, Products::where('name', 'like', 'bulk%')->count());
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function mappingRoles(): array
    {
        return [
            'marketplace-user' => [MarketplaceUserRole::class],
            'marketplace-vendor' => [MarketplaceVendorRole::class],
        ];
    }

    /**
     * The mapping scopes look up the account's products and plans in a subquery, which LimitScope must not cap.
     *
     * @dataProvider mappingRoles
     */
    public function test_an_account_with_more_products_than_the_row_cap_sees_all_its_store_links(string $role): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->linkedProduct("seller $i", self::SELLER);
        }

        $this->linkedProduct('buyer 1', self::BUYER);

        $this->actAs(self::SELLER, self::SELLER, $role);

        $expected = array_map(fn (int $i) => "seller $i", range(1, 30));

        //  An explicit limit, because LimitScope also caps the outer query when it has none.
        $this->assertEqualsCanonicalizing($expected, ProductMappings::query()->limit(100)->pluck('external_product_id')->all());
        $this->assertEqualsCanonicalizing($expected, ProductCatalogMappings::query()->limit(100)->pluck('external_catalog_id')->all());
    }

    /**
     * @dataProvider mappingRoles
     */
    public function test_another_account_sees_no_store_link_of_a_public_product(string $role): void
    {
        $this->linkedProduct('seller 1', self::SELLER);

        $this->actAs(self::BUYER, self::BUYER, $role);

        $this->assertSame(0, ProductMappings::query()->count());
        $this->assertSame(0, ProductCatalogMappings::query()->count());
    }

    private function assertNames(array $expected, string $model): void
    {
        $this->assertEqualsCanonicalizing($expected, $model::query()->pluck('name')->all(), $model);
    }

    private function actAs(int $userId, int $accountId, string $role): void
    {
        DB::table('iam_user_roles')->insert([
            'iam_user_id' => $userId,
            'iam_account_id' => $accountId,
            'name' => $role::NAME,
            'class' => $role,
            'level' => $role::LEVEL,
            'is_active' => true,
        ]);

        UserHelper::setCurrentUserAndAccount(
            Users::withoutGlobalScopes()->findOrFail($userId),
            Accounts::withoutGlobalScopes()->findOrFail($accountId),
        );
    }

    private function uuid(string $table, string $name): string
    {
        return DB::table($table)->where('name', $name)->value('uuid');
    }

    private function product(string $name, int $account, int $market, ?bool $public, bool $active = true): int
    {
        return DB::table('marketplace_products')->insertGetId([
            'name' => $name,
            'iam_account_id' => $account,
            'iam_user_id' => $account,
            'marketplace_market_id' => $market,
            'is_public' => $public,
            'is_active' => $active,
        ]);
    }

    private function plan(int $productId, string $name, int $account, bool $public = true): int
    {
        return DB::table('marketplace_product_catalogs')->insertGetId([
            'name' => $name,
            'price' => 10,
            'marketplace_product_id' => $productId,
            'iam_account_id' => $account,
            'iam_user_id' => $account,
            'is_public' => $public,
        ]);
    }

    /** A public product with one plan, both linked to a store under $name. */
    private function linkedProduct(string $name, int $account): void
    {
        $productId = $this->product($name, $account, 1, true);
        $planId = $this->plan($productId, "$name plan", $account);

        DB::table('marketplace_product_mappings')->insert([
            'marketplace_product_id' => $productId,
            'marketplace_provider_id' => 1,
            'external_product_id' => $name,
        ]);
        DB::table('marketplace_product_catalog_mappings')->insert([
            'marketplace_product_catalog_id' => $planId,
            'marketplace_provider_id' => 1,
            'external_catalog_id' => $name,
        ]);
    }

    private function seed(): void
    {
        foreach ([self::SELLER, self::BUYER, self::COLLEAGUE] as $id) {
            DB::table('iam_users')->insert(['id' => $id, 'fullname' => "User $id"]);
            DB::table('iam_accounts')->insert(['id' => $id, 'name' => "Account $id", 'iam_user_id' => $id]);
        }

        DB::table('marketplace_markets')->insert([
            ['id' => 1, 'name' => 'Public market', 'common_domain_id' => 1, 'common_currency_id' => 1, 'common_language_id' => 1, 'common_country_id' => 1, 'is_public' => true, 'is_active' => true, 'iam_account_id' => self::SELLER, 'iam_user_id' => self::SELLER],
            ['id' => 2, 'name' => 'Private market', 'common_domain_id' => 1, 'common_currency_id' => 1, 'common_language_id' => 1, 'common_country_id' => 1, 'is_public' => false, 'is_active' => true, 'iam_account_id' => self::SELLER, 'iam_user_id' => self::SELLER],
        ]);

        $public = $this->product('public', self::SELLER, 1, true);
        $this->plan($public, 'public plan', self::SELLER);
        $this->plan($public, 'hidden plan', self::SELLER, false);
        $this->plan($this->product('private', self::SELLER, 1, false), 'private plan', self::SELLER);
        $this->plan($this->product('unset', self::SELLER, 1, null), 'unset plan', self::SELLER);
        $this->product('public inactive', self::SELLER, 1, true, false);
        $this->plan($this->product('private market', self::SELLER, 2, true), 'private market plan', self::SELLER);
        $this->plan($this->product('buyer-draft', self::BUYER, 1, false), 'buyer-draft plan', self::BUYER);
    }

    /**
     * The marketplace tables and views are the ones in schemas/; the rest holds only the columns they read.
     */
    private function createSchema(): void
    {
        DB::unprepared("CREATE SCHEMA {$this->schema}; SET search_path TO {$this->schema}, public;");

        DB::unprepared(<<<'SQL'
            CREATE TYPE subscription_type AS ENUM ('hourly', 'monthly');
            CREATE TYPE product_type AS ENUM ('onetime', 'product', 'service');
            CREATE TABLE iam_users (id bigint PRIMARY KEY, uuid uuid DEFAULT gen_random_uuid(), fullname text, deleted_at timestamptz);
            CREATE TABLE iam_accounts (id bigint PRIMARY KEY, uuid uuid DEFAULT gen_random_uuid(), name text, description text, iam_user_id bigint, deleted_at timestamptz);
            CREATE TABLE iam_user_roles (id bigserial, uuid uuid DEFAULT gen_random_uuid(), iam_user_id bigint, iam_account_id bigint, name text, class text, level int, is_active boolean, deleted_at timestamptz);
            CREATE TABLE common_categories (id bigint, name text);
            CREATE TABLE common_currencies (id bigint, code text);
            CREATE TABLE partnership_accounts (iam_account_id bigint, meeting_link text);
            CREATE SEQUENCE marketplace_markets_id_seq;
            CREATE SEQUENCE marketplace_products_id_seq;
            CREATE SEQUENCE marketplace_product_catalogs_id_seq;
            CREATE SEQUENCE marketplace_product_mappings_id_seq;
            CREATE SEQUENCE marketplace_product_catalog_mappings_id_seq;
        SQL);

        foreach (['markets', 'products', 'product_catalogs', 'product_mappings', 'product_catalog_mappings', 'products_perspective', 'product_catalogs_perspective'] as $file) {
            DB::unprepared(file_get_contents(__DIR__."/../../schemas/marketplace_$file.sql"));
        }
    }

    private function bootContainer(int $port, string $password): void
    {
        $app = new Application(sys_get_temp_dir());
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $app->instance('request', Request::create('/marketplace/products'));
        $app->instance('config', new Repository([
            'app' => ['timezone' => 'UTC'],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]]],
            'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => $port,
                'database' => 'postgres',
                'username' => 'postgres',
                'password' => $password,
                'charset' => 'utf8',
                'search_path' => [$this->schema, 'public'],
            ]]],
            'iam' => ['auth_bypass_uris' => []],
            'marketplace' => ['scopes' => ['global' => [AuthorizationScope::class, LimitScope::class]]],
        ]));

        foreach ([EventServiceProvider::class, CacheServiceProvider::class, DatabaseServiceProvider::class] as $provider) {
            $app->register($provider);
        }

        $app->boot();
    }
}
