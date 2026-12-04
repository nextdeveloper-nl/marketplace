<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Database\Models\Orders;
use NextDeveloper\Marketplace\Database\Models\OrderStatusHistories;

/**
 * Moves an order through its stages from the panel: new > accepted > prepared > dispatched > delivered,
 * or cancelled from any open stage. Each move sets the stage's *_at time and writes a history row.
 * Statuses are lowercase, as the Shopify fulfilment reconciler reads them (it pushes dispatched,
 * delivered and cancelled orders to the store on its next run).
 */
class OrderTransitionsService
{
    /**
     * Stage => the stages an order may come from.
     *
     * @var array<string, array<int, string>>
     */
    public const TRANSITIONS = [
        'accepted' => ['new', 'pending'],
        'prepared' => ['new', 'pending', 'accepted'],
        'dispatched' => ['accepted', 'prepared'],
        'delivered' => ['dispatched', 'shipped'],
        'cancelled' => ['new', 'pending', 'accepted', 'prepared'],
    ];

    /**
     * @throws NotAllowedException|NotFoundException
     */
    public static function transition(string $ref, string $to, ?string $note = null): Orders
    {
        if (! array_key_exists($to, self::TRANSITIONS)) {
            throw new NotAllowedException('Unknown order stage. Use one of: '.implode(', ', array_keys(self::TRANSITIONS)).'.');
        }

        $order = Orders::where('uuid', $ref)->first();

        if (! $order) {
            throw new NotFoundException('Order not found.');
        }

        if ((int) $order->iam_account_id !== (int) UserHelper::currentAccount()->id || ! UserHelper::can('update', $order)) {
            throw new NotAllowedException('You are not allowed to change this order.');
        }

        $from = strtolower(trim((string) $order->status)) ?: 'new';

        if (! in_array($from, self::TRANSITIONS[$to], true)) {
            throw new NotAllowedException("An order that is {$from} cannot be marked {$to}.");
        }

        $now = Carbon::now();

        DB::transaction(function () use ($order, $from, $to, $note, $now) {
            $order->update([
                'status' => $to,
                $to.'_at' => $now,
            ]);

            // No role grants order_status_history writes; the order update above is the permission check.
            OrderStatusHistories::withoutEvents(fn () => OrderStatusHistories::create([
                'marketplace_order_id' => $order->id,
                'old_status' => $from,
                'new_status' => $to,
                'changed_at' => $now,
                'notes' => $note,
                'iam_account_id' => $order->iam_account_id,
                'iam_user_id' => UserHelper::me()?->id,
            ]));
        });

        CacheHelper::deleteKeys(Orders::class, $order->uuid);

        return $order->fresh();
    }

    /**
     * The order's status changes, oldest first, for the order side panel.
     *
     * @return array{status: string, next: array<int, string>, history: array<int, array{from: ?string, to: string, at: ?string, note: ?string}>}
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function timeline(string $ref): array
    {
        $order = Orders::where('uuid', $ref)->first();

        if (! $order) {
            throw new NotFoundException('Order not found.');
        }

        if (! UserHelper::can('read', $order)) {
            throw new NotAllowedException('You are not allowed to see this order.');
        }

        $history = OrderStatusHistories::withoutGlobalScopes()
            ->where('marketplace_order_id', $order->id)
            ->whereNull('deleted_at')
            ->orderBy('changed_at')
            ->get()
            ->map(fn (OrderStatusHistories $row) => [
                'from' => $row->old_status,
                'to' => $row->new_status,
                'at' => $row->changed_at ? Carbon::parse($row->changed_at)->toIso8601String() : null,
                'note' => $row->notes,
            ])
            ->all();

        return [
            'status' => strtolower(trim((string) $order->status)) ?: 'new',
            'next' => self::nextStages($order),
            'history' => $history,
        ];
    }

    /**
     * The stages an order can move to from where it is now.
     *
     * @return array<int, string>
     */
    public static function nextStages(Orders $order): array
    {
        $from = strtolower(trim((string) $order->status)) ?: 'new';

        return array_keys(array_filter(self::TRANSITIONS, fn (array $sources) => in_array($from, $sources, true)));
    }
}
