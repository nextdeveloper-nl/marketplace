<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Support\Facades\Log;
use NextDeveloper\IAM\Database\Models\Accounts;
use NextDeveloper\Marketplace\Services\AbstractServices\AbstractMarketsService;
use Throwable;

/**
 * This class is responsible from managing the data for Markets
 *
 * Class MarketsService.
 *
 * @package NextDeveloper\Marketplace\Database\Models
 */
class MarketsService extends AbstractMarketsService
{

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * Creates a market and queues the bucket for the account's product images (leo4#1641). A problem with the bucket
     * never fails the market: it is logged, and the next image upload queues the bucket again.
     */
    public static function create(array $data)
    {
        $market = parent::create($data);

        try {
            $account = Accounts::withoutGlobalScopes()->find($market->iam_account_id);

            if ($account) {
                MarketplaceBucketsService::queue($account);
            }
        } catch (Throwable $e) {
            Log::error('[MarketsService] The bucket for product images could not be queued', [
                'market' => $market->uuid,
                'error' => $e->getMessage(),
            ]);
        }

        return $market;
    }
}
