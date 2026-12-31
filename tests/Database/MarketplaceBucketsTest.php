<?php

namespace NextDeveloper\Marketplace\Tests\Database;

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\IAM\Database\Models\Accounts;
use NextDeveloper\Marketplace\Services\MarketplaceBucketsService;
use NextDeveloper\S3\Database\Models\Buckets;
use PHPUnit\Framework\TestCase;

/**
 * The bucket for an account's product images (leo4#1641) against a real Postgres and a fake S3 server.
 *
 * Needs a throwaway Postgres on this machine and the S3 module, and is skipped without them. It never reads the
 * application's .env. See ProductIndustriesTest for how to start the database.
 */
class MarketplaceBucketsTest extends TestCase
{
    private const SERVER = '11111111-1111-4111-8111-111111111111';

    private string $schema;

    private MockHandler $s3;

    /** @var list<CommandInterface> */
    private array $commands = [];

    protected function setUp(): void
    {
        $port = getenv('MARKETPLACE_TEST_PG_PORT');

        if (! $port || ! class_exists(Buckets::class)) {
            $this->markTestSkipped('Set MARKETPLACE_TEST_PG_PORT to a throwaway local Postgres, with the S3 module installed.');
        }

        $this->schema = 'buckets_'.bin2hex(random_bytes(4));
        $this->s3 = new MockHandler;
        $this->bootContainer((int) $port, (string) getenv('MARKETPLACE_TEST_PG_PASSWORD'));

        DB::statement("CREATE SCHEMA {$this->schema}");
        DB::statement("SET search_path TO {$this->schema}");
        DB::statement('CREATE TABLE iam_accounts (id bigserial PRIMARY KEY, uuid uuid NOT NULL DEFAULT gen_random_uuid(), name text, iam_user_id bigint, deleted_at timestamptz)');
        DB::statement('CREATE TABLE s3_servers (id bigserial PRIMARY KEY, uuid uuid NOT NULL, deleted_at timestamptz)');
        DB::statement("CREATE TABLE s3_buckets (id bigserial PRIMARY KEY, uuid uuid NOT NULL DEFAULT gen_random_uuid(), s3_server_id bigint, iam_account_id bigint, name text, bucket_name text, tags text[] NOT NULL DEFAULT '{}', created_at timestamptz, updated_at timestamptz, deleted_at timestamptz)");
        DB::table('iam_accounts')->insert([['name' => 'one'], ['name' => 'two']]);
        DB::table('s3_servers')->insert(['uuid' => self::SERVER]);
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

    public function test_only_the_accounts_own_live_bucket_is_found(): void
    {
        $this->assertNull(MarketplaceBucketsService::find($this->account(1)));

        $this->bucket(1, ['deleted_at' => now()]);
        $this->assertNull(MarketplaceBucketsService::find($this->account(1)));

        $this->bucket(1);
        $this->assertNotNull(MarketplaceBucketsService::find($this->account(1)));
        $this->assertNull(MarketplaceBucketsService::find($this->account(2)));
    }

    public function test_an_existing_bucket_is_returned_and_a_name_taken_by_another_account_is_refused(): void
    {
        $this->bucket(1);
        $this->assertSame(1, MarketplaceBucketsService::ensure($this->account(1))->id);

        $this->bucket(1, ['bucket_name' => MarketplaceBucketsService::bucketName($this->account(2))]);
        $this->expectException(NotAllowedException::class);
        MarketplaceBucketsService::ensure($this->account(2));
    }

    public function test_a_bucket_is_ready_only_after_the_server_created_it_and_the_policy_was_set(): void
    {
        $this->bucket(1);
        $bucket = MarketplaceBucketsService::find($this->account(1));

        $this->s3->append(fn (CommandInterface $command) => new S3Exception('Not found', $command, ['response' => new Response(404)]));
        $this->assertFalse(MarketplaceBucketsService::prepare($bucket));
        $this->assertFalse(MarketplaceBucketsService::isReady(MarketplaceBucketsService::find($this->account(1))));

        $this->s3->append($this->record(), $this->record());
        $this->assertTrue(MarketplaceBucketsService::prepare($bucket));
        $this->assertTrue(MarketplaceBucketsService::isReady(MarketplaceBucketsService::find($this->account(1))));
        $this->assertSame('PutBucketPolicy', $this->commands[1]->getName());
        $this->assertSame($bucket->bucket_name, $this->commands[1]['Bucket']);
    }

    public function test_the_policy_allows_reading_files_and_nothing_else(): void
    {
        $statement = json_decode(MarketplaceBucketsService::publicReadPolicy('marketplace-x'), true)['Statement'];

        $this->assertCount(1, $statement);
        $this->assertSame('s3:GetObject', $statement[0]['Action']);
        $this->assertSame('arn:aws:s3:::marketplace-x/*', $statement[0]['Resource']);
    }

    public function test_an_image_is_stored_only_in_a_ready_bucket(): void
    {
        $image = tempnam(sys_get_temp_dir(), 'bucket-test-');
        file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

        try {
            $this->bucket(1);
            $this->assertNull(MarketplaceBucketsService::put($this->account(1), $image));

            DB::table('s3_buckets')->update(['tags' => '{'.MarketplaceBucketsService::READY_TAG.'}']);
            $this->s3->append($this->record());
            $stored = MarketplaceBucketsService::put($this->account(1), $image);

            $name = MarketplaceBucketsService::bucketName($this->account(1));
            $this->assertStringStartsWith("https://s3.test/{$name}/products/", $stored['cdn_url']);
            $this->assertStringEndsWith('.png', $stored['cdn_url']);
            $this->assertSame('s3-marketplace', $stored['disk']);
            $this->assertSame('image/png', $stored['mime_type']);
            $this->assertSame($name, $stored['custom_properties']['bucket']);
            $this->assertSame($name, $this->commands[0]['Bucket']);
            $this->assertStringContainsString('immutable', $this->commands[0]['CacheControl']);

            file_put_contents($image, '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>');
            $this->expectException(NotAllowedException::class);
            MarketplaceBucketsService::put($this->account(1), $image);
        } finally {
            unlink($image);
        }
    }

    public function test_automatic_buckets_are_off_unless_everything_is_configured(): void
    {
        $this->assertFalse(MarketplaceBucketsService::isEnabled());

        config(['marketplace.images.auto_bucket' => true]);
        $this->assertTrue(MarketplaceBucketsService::isEnabled());

        config(['filesystems.disks.s3-marketplace.secret' => null]);
        $this->assertFalse(MarketplaceBucketsService::isEnabled());
        $this->assertNull(MarketplaceBucketsService::find($this->account(1)));
    }

    private function record(): callable
    {
        return function (CommandInterface $command) {
            $this->commands[] = $command;

            return new Result(['Body' => Utils::streamFor('')]);
        };
    }

    private function account(int $id): Accounts
    {
        return Accounts::withoutGlobalScopes()->find($id);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function bucket(int $accountId, array $columns = []): void
    {
        $name = MarketplaceBucketsService::bucketName($this->account($accountId));

        DB::table('s3_buckets')->insert($columns + ['s3_server_id' => 1, 'iam_account_id' => $accountId, 'name' => $name, 'bucket_name' => $name]);
    }

    private function bootContainer(int $port, string $password): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([
            'app' => ['timezone' => 'UTC'],
            'database' => [
                'default' => 'pgsql',
                'connections' => ['pgsql' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => $port, 'database' => 'postgres', 'username' => 'postgres', 'password' => $password, 'charset' => 'utf8']],
            ],
            'filesystems' => ['default' => 'local', 'disks' => ['s3-marketplace' => [
                'driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'endpoint' => 'https://s3.test', 'use_path_style_endpoint' => true, 'handler' => $this->s3,
            ]]],
            'marketplace' => ['images' => ['disk' => 's3-marketplace', 'server' => self::SERVER, 'auto_bucket' => false]],
        ]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        foreach ([EventServiceProvider::class, DatabaseServiceProvider::class, FilesystemServiceProvider::class] as $provider) {
            $app->register($provider);
        }

        $app->boot();
    }
}
