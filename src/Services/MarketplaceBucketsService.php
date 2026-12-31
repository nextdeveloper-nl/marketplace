<?php

namespace NextDeveloper\Marketplace\Services;

use Aws\S3\Exception\S3Exception;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use NextDeveloper\Commons\Database\Models\Currencies;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\IAM\Database\Models\Accounts;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Jobs\EnsureMarketplaceBucketJob;
use NextDeveloper\S3\Database\Models\Accounts as S3Accounts;
use NextDeveloper\S3\Database\Models\Buckets;
use NextDeveloper\S3\Database\Models\Servers;
use NextDeveloper\S3\Services\AccountsService as S3AccountsService;
use NextDeveloper\S3\Services\BucketsService;

/**
 * The S3 bucket that holds the product images of one account (leo4#1641).
 *
 * An account that owns a market gets one bucket, shared by all its markets and named after the account. It is an
 * ordinary bucket of the S3 module: it belongs to the customer's account and its usage is billed there, Pay As You
 * Go. The platform writes the images with its own credentials (the disk `marketplace.images.disk`, with the bucket
 * name replaced); no key is created for the customer.
 *
 * The S3 module is optional. Without it, or without the settings, nothing here creates a bucket and uploads use
 * `marketplace.images.fallback_disk`.
 */
class MarketplaceBucketsService
{
    public const BUCKET_PREFIX = 'marketplace-';

    /** Tag on the s3_buckets row once the bucket exists on the server and its images are publicly readable. */
    public const READY_TAG = 'marketplace-images';

    private const OBJECT_DIRECTORY = 'products';

    /** Object names are random and never reused, so a browser may keep an image instead of downloading it again. */
    private const CACHE_CONTROL = 'public, max-age=31536000, immutable';

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /**
     * Whether new markets get a bucket automatically.
     */
    public static function isEnabled(): bool
    {
        return (bool) config('marketplace.images.auto_bucket') && self::isAvailable();
    }

    /**
     * Whether buckets can be used at all: the S3 module is installed and the server and disk are configured.
     */
    public static function isAvailable(): bool
    {
        return class_exists(Buckets::class)
            && filled(config('marketplace.images.server'))
            && self::diskConfig() !== null;
    }

    public static function bucketName(Accounts $account): string
    {
        return self::BUCKET_PREFIX.$account->uuid;
    }

    /**
     * The account's bucket, or null when it has none yet.
     */
    public static function find(Accounts $account): ?Buckets
    {
        $server = self::isAvailable() ? self::server() : null;

        if (! $server) {
            return null;
        }

        return Buckets::withoutGlobalScopes()
            ->where('bucket_name', self::bucketName($account))
            ->where('s3_server_id', $server->id)
            ->where('iam_account_id', $account->id)
            ->whereNull('deleted_at')
            ->first();
    }

    public static function isReady(?Buckets $bucket): bool
    {
        return $bucket !== null && in_array(self::READY_TAG, (array) $bucket->tags, true);
    }

    /**
     * Queues the creation of the account's bucket. Does nothing when automatic buckets are off, the bucket is ready,
     * or jobs would run inside the current request: creating a bucket switches the current user to the administrator.
     */
    public static function queue(Accounts $account): void
    {
        if (! self::isEnabled() || config('queue.connections.'.config('queue.default').'.driver') === 'sync') {
            return;
        }

        if (self::isReady(self::find($account))) {
            return;
        }

        EnsureMarketplaceBucketJob::dispatch($account->id)->afterCommit();
    }

    /**
     * Creates the account's bucket record, once, and asks the storage server to create the bucket. The server does
     * that asynchronously; prepare() finishes the work when the bucket exists.
     *
     * For queue jobs and commands only, never inside a web request (see queue()).
     *
     * @throws NotAllowedException when the bucket cannot be created for this account
     */
    public static function ensure(Accounts $account): Buckets
    {
        if (! self::isAvailable()) {
            throw new NotAllowedException('Marketplace buckets are not configured on this installation.');
        }

        $server = self::server();

        if (! $server) {
            throw new NotAllowedException('The storage server for marketplace buckets cannot be found.');
        }

        if ($bucket = self::find($account)) {
            return $bucket;
        }

        $name = self::bucketName($account);

        $taken = Buckets::withoutGlobalScopes()
            ->where('s3_server_id', $server->id)
            ->where('bucket_name', $name)
            ->whereNull('deleted_at')
            ->exists();

        if ($taken) {
            throw new NotAllowedException("The bucket {$name} belongs to another account.");
        }

        $owner = Users::withoutGlobalScopes()->find($account->iam_user_id);

        if (! $owner) {
            throw new NotAllowedException('The account has no owner, so a bucket cannot be created for it.');
        }

        $previousUser = UserHelper::me();
        $previousAccount = $previousUser ? UserHelper::currentAccount() : null;

        if (! $previousUser) {
            UserHelper::setCurrentUserAndAccount($owner, $account);
        }

        try {
            return UserHelper::runAsAdmin(fn () => self::createBucket($account, $owner, $server, $name));
        } finally {
            // The S3 module elevates to the administrator again inside runAsAdmin(), and UserHelper remembers only
            // one previous identity, so runAsAdmin() alone would leave the caller as the administrator.
            UserHelper::setCurrentUserAndAccount($previousUser ?? $owner, $previousAccount ?? $account);
        }
    }

    /**
     * Makes the images in the bucket publicly readable (reading only, not listing) and marks the bucket ready.
     *
     * @return bool false while the storage server has not created the bucket yet
     */
    public static function prepare(Buckets $bucket): bool
    {
        if (self::isReady($bucket)) {
            return true;
        }

        $client = self::storage($bucket->bucket_name)->getClient();

        try {
            $client->headBucket(['Bucket' => $bucket->bucket_name]);
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404) {
                return false;
            }

            throw $e;
        }

        $client->putBucketPolicy([
            'Bucket' => $bucket->bucket_name,
            'Policy' => self::publicReadPolicy($bucket->bucket_name),
        ]);

        $bucket->tags = array_values(array_unique([...(array) $bucket->tags, self::READY_TAG]));
        $bucket->saveQuietly();

        return true;
    }

    public static function publicReadPolicy(string $bucketName): string
    {
        return json_encode([
            'Version' => '2012-10-17',
            'Statement' => [[
                'Effect' => 'Allow',
                'Principal' => '*',
                'Action' => 's3:GetObject',
                'Resource' => "arn:aws:s3:::{$bucketName}/*",
            ]],
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Stores an image in the account's bucket.
     *
     * @param  string  $path  local path of the image
     * @return array{cdn_url: string, disk: string, size: int, mime_type: string, custom_properties: array<string, mixed>}|null
     *                                                                                                                          media columns, or null when the account has no bucket that is ready
     */
    public static function put(Accounts $account, string $path): ?array
    {
        $bucket = self::find($account);

        if (! self::isReady($bucket)) {
            return null;
        }

        $mimeType = (string) mime_content_type($path);
        $extension = self::EXTENSIONS[$mimeType] ?? null;

        if ($extension === null) {
            throw new NotAllowedException("A file of type {$mimeType} cannot be stored as a product image.");
        }

        $objectPath = self::OBJECT_DIRECTORY.'/'.Str::uuid()->toString().'.'.$extension;
        $storage = self::storage($bucket->bucket_name);
        $stream = fopen($path, 'rb');

        try {
            $storage->put($objectPath, $stream, [
                'visibility' => 'public',
                'ContentType' => $mimeType,
                'CacheControl' => self::CACHE_CONTROL,
            ]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [
            'cdn_url' => $storage->url($objectPath),
            'disk' => (string) config('marketplace.images.disk'),
            'size' => (int) filesize($path),
            'mime_type' => $mimeType,
            'custom_properties' => [
                'id' => $objectPath,
                'public_id' => $objectPath,
                'path' => $objectPath,
                'bucket' => $bucket->bucket_name,
                'type' => 'image',
                'extension' => $extension,
                'privacy' => 'public',
            ],
        ];
    }

    /**
     * The configured disk, pointed at one bucket.
     */
    public static function storage(string $bucketName): Filesystem
    {
        return Storage::build(array_merge((array) self::diskConfig(), [
            'bucket' => $bucketName,
            'visibility' => 'public',
            'throw' => true,
        ]));
    }

    /**
     * What the create-market form shows before it creates a bucket: whether the current account already has one, and
     * the prices the account will pay. A price that cannot be determined is null, never a guess.
     *
     * @return array{enabled: bool, has_bucket: bool, monthly_fee: float|null, storage_price_per_gb: float|null, download_price_per_gb: float|null, currency: string|null}
     */
    public static function storageInfo(): array
    {
        $info = [
            'enabled' => self::isEnabled(),
            'has_bucket' => false,
            'monthly_fee' => null,
            'storage_price_per_gb' => null,
            'download_price_per_gb' => null,
            'currency' => null,
        ];

        $server = $info['enabled'] ? self::server() : null;

        if (! $server) {
            return $info;
        }

        $account = UserHelper::currentAccount();
        $package = S3AccountsService::getActivePackageForServer($account->id, $server);

        $catalogs = ProductCatalogs::withoutGlobalScopes()->whereNull('deleted_at');
        $catalog = $package
            ? $catalogs->where('uuid', $package['product_catalog_id'])->first()
            : $catalogs->where('marketplace_product_id', $server->marketplace_product_id)
                ->where('sku', 's3-payg-'.$server->uuid)
                ->first();

        $price = $package['price'] ?? $catalog?->price;
        $args = (array) ($package['args'] ?? $catalog?->args);
        $currency = $catalog ? Currencies::withoutGlobalScopes()->find($catalog->common_currency_id) : null;

        return array_merge($info, [
            'has_bucket' => self::find($account) !== null,
            'monthly_fee' => self::price($price),
            'storage_price_per_gb' => self::price($args['overage_price_per_gb_storage'] ?? null),
            'download_price_per_gb' => self::price(config('s3.packaging.egress_overage_price_per_gb')),
            'currency' => $currency?->code,
        ]);
    }

    /**
     * Ids of the accounts that own at least one market.
     *
     * @return list<int>
     */
    public static function accountIdsWithMarkets(): array
    {
        return Markets::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereNotNull('iam_account_id')
            ->distinct()
            ->orderBy('iam_account_id')
            ->pluck('iam_account_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private static function createBucket(Accounts $account, Users $owner, Servers $server, string $name): Buckets
    {
        $s3Account = S3Accounts::withoutGlobalScopes()
            ->where('iam_account_id', $account->id)
            ->whereNull('deleted_at')
            ->first();

        // Ids, not uuids: a uuid is looked up with the administrator's own scope, which may not include this account.
        $s3Account ??= S3AccountsService::create([
            'iam_account_id' => $account->id,
            'iam_user_id' => $owner->id,
            'slug' => $account->uuid,
        ]);

        // The label is unique per server and a deleted bucket keeps its label, so a second bucket needs another one.
        $labelTaken = Buckets::withoutGlobalScopes()
            ->where('s3_server_id', $server->id)
            ->where('name', $name)
            ->exists();

        $bucket = BucketsService::create([
            's3_account_id' => $s3Account->id,
            's3_server_id' => $server->id,
            'iam_account_id' => $account->id,
            'iam_user_id' => $owner->id,
            'name' => $labelTaken ? $name.'-'.Str::lower(Str::random(6)) : $name,
            'bucket_name' => $name,
        ]);

        Log::info('[MarketplaceBucketsService] Bucket created for the product images of an account', [
            'account' => $account->uuid,
            'bucket' => $bucket->uuid,
        ]);

        return $bucket;
    }

    private static function server(): ?Servers
    {
        $uuid = (string) config('marketplace.images.server');

        if (! Str::isUuid($uuid)) {
            return null;
        }

        return Servers::withoutGlobalScopes()->where('uuid', $uuid)->whereNull('deleted_at')->first();
    }

    /**
     * @return array<string, mixed>|null null when the disk cannot be used
     */
    private static function diskConfig(): ?array
    {
        $config = config('filesystems.disks.'.config('marketplace.images.disk'));

        if (! is_array($config) || ($config['driver'] ?? null) !== 's3' || blank($config['key'] ?? null) || blank($config['secret'] ?? null)) {
            return null;
        }

        return $config;
    }

    private static function price(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
