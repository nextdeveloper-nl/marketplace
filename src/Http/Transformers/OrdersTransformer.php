<?php

namespace NextDeveloper\Marketplace\Http\Transformers;

use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\IAM\Database\Models\Accounts;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\Orders;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\Providers;
use NextDeveloper\Marketplace\Http\Transformers\AbstractTransformers\AbstractOrdersTransformer;

/**
 * Class OrdersTransformer. This class is being used to manipulate the data we are serving to the customer
 *
 * The generated parent resolves each foreign key with a scoped query per row, which re-reads the
 * user's roles every time (about 13 queries per order, ~24 s for a page of 100). The order itself
 * is already authorized and only the related uuids are exposed, so they are resolved without the
 * authorization scope and memoized for the lifetime of this transformer.
 */
class OrdersTransformer extends AbstractOrdersTransformer
{
    /**
     * @var array<class-string, array<int, string|null>>
     */
    private array $uuidCache = [];

    /**
     * @return array
     */
    public function transform(Orders $model)
    {
        return $this->buildPayload(
            [
                'id' => $model->uuid,
                'marketplace_market_id' => $this->uuidOf(Markets::class, $model->marketplace_market_id),
                'marketplace_provider_id' => $this->uuidOf(Providers::class, $model->marketplace_provider_id),
                'marketplace_product_id' => $this->uuidOf(Products::class, $model->marketplace_product_id),
                'external_order_id' => $model->external_order_id,
                'external_order_number' => $model->external_order_number,
                'status' => $model->status,
                'ordered_at' => $model->ordered_at,
                'accepted_at' => $model->accepted_at,
                'prepared_at' => $model->prepared_at,
                'dispatched_at' => $model->dispatched_at,
                'delivered_at' => $model->delivered_at,
                'cancelled_at' => $model->cancelled_at,
                'customer_data' => $model->customer_data,
                'delivery_address' => $model->delivery_address,
                'marketplace_metadata' => $model->marketplace_metadata,
                'subtotal_amount' => $model->subtotal_amount,
                'delivery_fee' => $model->delivery_fee,
                'service_fee' => $model->service_fee,
                'tax_amount' => $model->tax_amount,
                'discount_amount' => $model->discount_amount,
                'total_amount' => $model->total_amount,
                'order_type' => $model->order_type,
                'delivery_method' => $model->delivery_method,
                'estimated_delivery_time' => $model->estimated_delivery_time,
                'raw_order_data' => $model->raw_order_data,
                'last_synced_at' => $model->last_synced_at,
                'sync_error_message' => $model->sync_error_message,
                'iam_account_id' => $this->uuidOf(Accounts::class, $model->iam_account_id),
                'iam_user_id' => $this->uuidOf(Users::class, $model->iam_user_id),
                'created_at' => $model->created_at,
                'updated_at' => $model->updated_at,
                'deleted_at' => $model->deleted_at,
                'customer_note' => $model->customer_note,
                'external_line_id' => $model->external_line_id,
                'tags' => $model->tags,
                'provider' => $model->provider,
                'order_no' => $model->order_no,
            ]
        );
    }

    /**
     * Resolves a related row's uuid once per id, skipping the per-row authorization lookups.
     *
     * @param  class-string  $modelClass
     */
    private function uuidOf(string $modelClass, ?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        if (! array_key_exists($id, $this->uuidCache[$modelClass] ?? [])) {
            $this->uuidCache[$modelClass][$id] = $modelClass::withoutGlobalScopes([AuthorizationScope::class, LimitScope::class])
                ->where('id', $id)
                ->value('uuid');
        }

        return $this->uuidCache[$modelClass][$id];
    }
}
