<?php

namespace NextDeveloper\Marketplace\Tests\Helpers;

use NextDeveloper\Marketplace\Services\ProductDocumentsService;
use PHPUnit\Framework\TestCase;

/**
 * leo4#1478: which disks may hold product documents. Uploads are refused with a clear 503 instead of failing
 * with a 500 on write when the disk is missing or not fully configured.
 */
class ProductDocumentsStorageTest extends TestCase
{
    private const S3_DISK = [
        'driver' => 's3',
        'key' => 'access-key',
        'secret' => 'secret-key',
        'bucket' => 'documents',
        'endpoint' => 'https://s3.example.test',
        'visibility' => 'private',
    ];

    public function test_an_unset_disk_is_refused(): void
    {
        $this->assertNotNull(ProductDocumentsService::storageProblem('', null));
    }

    public function test_public_storage_keywords_are_refused_even_when_configured(): void
    {
        $this->assertNotNull(ProductDocumentsService::storageProblem('local', ['driver' => 'local', 'root' => '/tmp']));
        $this->assertNotNull(ProductDocumentsService::storageProblem('publitio', null));
    }

    public function test_a_disk_missing_from_the_filesystems_config_is_refused(): void
    {
        $this->assertNotNull(ProductDocumentsService::storageProblem('marketplace-documents', null));
        $this->assertNotNull(ProductDocumentsService::storageProblem('marketplace-documents', []));
    }

    public function test_an_s3_disk_without_bucket_or_credentials_is_refused(): void
    {
        foreach (['bucket', 'key', 'secret'] as $setting) {
            $config = self::S3_DISK;
            $config[$setting] = null;
            $this->assertStringContainsString($setting, (string) ProductDocumentsService::storageProblem('s3-public', $config));

            $config[$setting] = '';
            $this->assertNotNull(ProductDocumentsService::storageProblem('s3-public', $config));
        }
    }

    public function test_a_fully_configured_s3_disk_is_accepted(): void
    {
        $this->assertNull(ProductDocumentsService::storageProblem('s3-public', self::S3_DISK));
        $this->assertNull(ProductDocumentsService::storageProblem('kyc', self::S3_DISK));
    }

    public function test_a_configured_non_s3_disk_is_accepted(): void
    {
        $this->assertNull(ProductDocumentsService::storageProblem('private-files', ['driver' => 'local', 'root' => '/srv/private']));
    }
}
