<?php

namespace NextDeveloper\Marketplace\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Services\ProductCsvImportService;

/**
 * leo4#1479: a large product CSV import. Runs as the user who uploaded the file, with that user's permissions
 * (no role bypass): the result is the same as an inline import. The rows and the state live in the cache, keyed by
 * the import id (see ProductCsvImportService).
 */
class ImportProductsCsvJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE_NAME = 'marketplace-sync';

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public string $importId)
    {
        $this->onQueue(self::QUEUE_NAME);
    }

    public function handle(): void
    {
        $state = Cache::get(ProductCsvImportService::CACHE_PREFIX.$this->importId);

        if (! is_array($state)) {
            return;
        }

        UserHelper::setUserById($state['iam_user_id']);
        UserHelper::setCurrentAccountById($state['iam_account_id']);

        ProductCsvImportService::runQueued($this->importId);
    }
}
