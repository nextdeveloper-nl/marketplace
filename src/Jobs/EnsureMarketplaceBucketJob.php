<?php

namespace NextDeveloper\Marketplace\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use NextDeveloper\IAM\Database\Models\Accounts;
use NextDeveloper\Marketplace\Services\MarketplaceBucketsService;
use Throwable;

/**
 * Creates the product image bucket of an account (leo4#1641) and opens it for public reading.
 *
 * The storage server creates the bucket asynchronously, so the job comes back until the bucket exists. It is safe to
 * run any number of times: an existing bucket is only completed, never created again.
 */
class EnsureMarketplaceBucketJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE_NAME = 'marketplace-sync';

    public const RETRY_SECONDS = 30;

    public int $tries = 10;

    public int $timeout = 120;

    public int $uniqueFor = 900;

    public function __construct(public int $accountId)
    {
        $this->queue = self::QUEUE_NAME;
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function backoff(): int
    {
        return self::RETRY_SECONDS;
    }

    public function handle(): void
    {
        $account = Accounts::withoutGlobalScopes()->whereNull('deleted_at')->find($this->accountId);

        if (! $account) {
            return;
        }

        if (! MarketplaceBucketsService::prepare(MarketplaceBucketsService::ensure($account))) {
            $this->release(self::RETRY_SECONDS);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('[EnsureMarketplaceBucketJob] The bucket for product images could not be made ready', [
            'iam_account_id' => $this->accountId,
            'error' => $exception?->getMessage(),
        ]);
    }
}
