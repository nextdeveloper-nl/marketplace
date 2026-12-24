<?php

namespace NextDeveloper\Marketplace\Tests\Database;

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationServiceProvider;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Marketplace\Database\Filters\ProductsPerspectiveQueryFilter;
use NextDeveloper\Marketplace\Database\Filters\ProductsQueryFilter;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\ProductsPerspective;
use NextDeveloper\Marketplace\Helpers\ProductIndustries;
use PHPUnit\Framework\TestCase;

/**
 * Product industries (leo4#1586) against a real Postgres: uuid <-> id conversion, refusal of unknown and deleted
 * industries, the bigint[] round trip through the model cast, the industry filter on the table and on the view.
 *
 * Needs a throwaway Postgres on this machine, and is skipped without one. It never reads the application's .env:
 *
 *   docker run -d --rm -e POSTGRES_PASSWORD=test -p 127.0.0.1:55432:5432 postgres:16
 *   MARKETPLACE_TEST_PG_PORT=55432 MARKETPLACE_TEST_PG_PASSWORD=test phpunit tests/Database/ProductIndustriesTest.php
 */
class ProductIndustriesTest extends TestCase
{
    private string $schema;

    /** @var array<string, string> industry name => uuid */
    private array $industries = [];

    protected function setUp(): void
    {
        $port = getenv('MARKETPLACE_TEST_PG_PORT');

        if (! $port) {
            $this->markTestSkipped('Set MARKETPLACE_TEST_PG_PORT to a throwaway local Postgres to run this test.');
        }

        $this->schema = 'industries_'.bin2hex(random_bytes(4));

        $this->bootContainer((int) $port, (string) getenv('MARKETPLACE_TEST_PG_PASSWORD'));

        DB::statement("CREATE SCHEMA {$this->schema}");
        DB::statement("SET search_path TO {$this->schema}");
        DB::statement('CREATE TABLE crm_industries (id bigserial PRIMARY KEY, uuid uuid NOT NULL DEFAULT gen_random_uuid(), name text NOT NULL, deleted_at timestamptz)');
        DB::statement('CREATE TABLE marketplace_products (id bigserial PRIMARY KEY, uuid uuid NOT NULL DEFAULT gen_random_uuid(), name text, industries bigint[], created_at timestamptz, updated_at timestamptz, deleted_at timestamptz)');
        DB::statement('CREATE VIEW marketplace_products_perspective AS SELECT id, uuid, name, deleted_at FROM marketplace_products');

        foreach (['Retail', 'Healthcare', 'Finance', 'Gone'] as $name) {
            DB::table('crm_industries')->insert(['name' => $name]);
            $this->industries[$name] = (string) DB::table('crm_industries')->where('name', $name)->value('uuid');
        }

        DB::table('crm_industries')->where('name', 'Gone')->update(['deleted_at' => now()]);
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

    public function test_uuids_become_ids_in_the_given_order(): void
    {
        $ids = ProductIndustries::toIds([$this->industries['Finance'], $this->industries['Retail'], $this->industries['Finance']]);

        $this->assertSame([$this->id('Finance'), $this->id('Retail')], $ids);
        $this->assertNull(ProductIndustries::toIds([]));
        $this->assertNull(ProductIndustries::toIds(null));
    }

    public function test_an_unknown_industry_is_refused(): void
    {
        $this->expectException(NotAllowedException::class);

        ProductIndustries::toIds([$this->industries['Retail'], '00000000-0000-4000-8000-000000000000']);
    }

    public function test_a_deleted_industry_is_refused_on_save(): void
    {
        $this->expectException(NotAllowedException::class);

        ProductIndustries::toIds([$this->industries['Gone']]);
    }

    public function test_the_stored_array_round_trips_and_reads_back_as_uuid_and_name(): void
    {
        $id = DB::table('marketplace_products')->insertGetId([
            'name' => 'p',
            'industries' => ProductIndustries::arrayLiteral([$this->id('Retail'), $this->id('Healthcare'), $this->id('Gone')]),
        ]);

        $stored = Products::withoutGlobalScopes()->find($id)->industries;

        $this->assertSame([$this->id('Retail'), $this->id('Healthcare'), $this->id('Gone')], $stored);

        // The deleted industry is left out instead of breaking the product; the rest is sorted by name.
        $this->assertSame([
            ['id' => $this->industries['Healthcare'], 'name' => 'Healthcare'],
            ['id' => $this->industries['Retail'], 'name' => 'Retail'],
        ], ProductIndustries::present($stored));

        $this->assertSame([], ProductIndustries::present(null));
        $this->assertSame([], ProductIndustries::present([]));
    }

    public function test_the_model_cast_writes_the_array(): void
    {
        $product = Products::withoutEvents(fn () => tap(new Products(['name' => 'cast']), function (Products $product) {
            $product->industries = [$this->id('Finance'), $this->id('Retail')];
            $product->saveQuietly();
        }));

        $this->assertSame('{'.$this->id('Finance').','.$this->id('Retail').'}', DB::table('marketplace_products')->where('id', $product->id)->value('industries'));
    }

    public function test_the_filter_returns_only_products_in_the_industries(): void
    {
        $this->product('retail', ['Retail']);
        $this->product('retail and finance', ['Retail', 'Finance']);
        $this->product('healthcare', ['Healthcare']);
        $this->product('none', null);
        $this->product('empty', []);

        $this->assertSame(['retail', 'retail and finance'], $this->filtered($this->industries['Retail']));
        $this->assertSame(['healthcare', 'retail and finance'], $this->filtered($this->industries['Healthcare'].','.$this->industries['Finance']));
        $this->assertSame([], $this->filtered('00000000-0000-4000-8000-000000000000'));
        $this->assertSame([], $this->filtered('not-a-uuid'));

        $this->assertSame(['retail', 'retail and finance'], $this->filtered($this->industries['Retail'], true));
        $this->assertSame([], $this->filtered('not-a-uuid', true));
    }

    public function test_the_request_rules_refuse_unknown_deleted_and_malformed_industries(): void
    {
        $validate = fn (array $data) => Validator::make($data, ProductIndustries::rules())->passes();

        $this->assertTrue($validate(['industries' => [$this->industries['Retail'], $this->industries['Finance']]]));
        $this->assertTrue($validate(['industries' => []]));
        $this->assertTrue($validate(['industries' => null]));

        $this->assertFalse($validate(['industries' => ['00000000-0000-4000-8000-000000000000']]));
        $this->assertFalse($validate(['industries' => [$this->industries['Gone']]]));
        // A malformed value must fail validation, not reach Postgres as a uuid (which would answer 500).
        $this->assertFalse($validate(['industries' => ['not-a-uuid']]));
        $this->assertFalse($validate(['industries' => [$this->industries['Retail'], $this->industries['Retail']]]));
        $this->assertFalse($validate(['industries' => $this->industries['Retail']]));
    }

    public function test_the_website_payload_gets_names_for_a_whole_page_at_once(): void
    {
        $this->assertSame(
            [7 => [['id' => $this->industries['Finance'], 'name' => 'Finance']], 8 => []],
            ProductIndustries::presentMany([7 => [$this->id('Finance')], 8 => null])
        );
        $this->assertSame([], ProductIndustries::presentMany([]));
    }

    /**
     * @return list<string>
     */
    private function filtered(string $value, bool $perspective = false): array
    {
        $request = Request::create('/marketplace/products', 'GET', ['industries' => $value]);

        $builder = $perspective
            ? (new ProductsPerspectiveQueryFilter($request))->apply(ProductsPerspective::withoutGlobalScopes())
            : (new ProductsQueryFilter($request))->apply(Products::withoutGlobalScopes());

        return $builder->orderBy('name')->pluck('name')->all();
    }

    /**
     * @param  list<string>|null  $industries
     */
    private function product(string $name, ?array $industries): void
    {
        DB::table('marketplace_products')->insert([
            'name' => $name,
            'industries' => $industries === null ? null : ProductIndustries::arrayLiteral(array_map(fn ($n) => $this->id($n), $industries)),
        ]);
    }

    private function id(string $name): int
    {
        return (int) DB::table('crm_industries')->where('name', $name)->value('id');
    }

    private function bootContainer(int $port, string $password): void
    {
        $app = new Application(sys_get_temp_dir());
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $app->instance('request', Request::create('/marketplace/products'));
        $app->instance('config', new Repository([
            'app' => ['timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en'],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => $port,
                'database' => 'postgres',
                'username' => 'postgres',
                'password' => $password,
                'charset' => 'utf8',
            ]]],
            'iam' => ['auth_bypass_uris' => []],
            'marketplace' => ['scopes' => ['global' => []]],
        ]));

        $app->instance('path.lang', sys_get_temp_dir());

        foreach ([EventServiceProvider::class, CacheServiceProvider::class, DatabaseServiceProvider::class, FilesystemServiceProvider::class, TranslationServiceProvider::class, ValidationServiceProvider::class] as $provider) {
            $app->register($provider);
        }

        $app->boot();
    }
}
