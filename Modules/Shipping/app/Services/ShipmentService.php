<?php

namespace Modules\Shipping\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Enums\StockMovementMovementType as MovementType;
use Modules\Inventory\Models\StockReservation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Shipping\Enums\ShipmentStatus as S;
use Modules\Shipping\Models\Shipment;

/**
 * The order's shipment (P15, state machine §6). Delivery is always by the store (D-01, BR-145): no marketer field,
 * route or permission exists, and there is no courier app (D-29).
 *
 * The order status is the single source of truth: OrderStateMachine calls syncWithOrder() inside its transaction,
 * so the shipment always follows the order. Every change is a row in shipment_events (BR-147). A refused shipment
 * goes back to the warehouse after inspection, and only the sound quantity returns to stock (D-64, D-111).
 */
class ShipmentService
{
    /** Order status => shipment status. */
    private const FOLLOWS = [
        'preparing' => 'preparing',
        'shipped' => 'out_for_delivery',
        'delivered' => 'delivered',
        'delivery_refused' => 'refused',
        'cancelled' => 'cancelled',
    ];

    /** Events that do not change the status. */
    public const NOTE_EVENTS = ['note', 'delivery_attempt_failed', 'tracking_updated'];

    public function __construct(private readonly StockService $stock, private readonly AuditLogger $audit) {}

    /** Called inside the checkout transaction, after the stock reservations. */
    public function openFor(Order $order, ?User $actor): Shipment
    {
        $shipment = new Shipment;
        $shipment->forceFill([
            'order_id' => $order->id,
            'warehouse_id' => $this->reservations($order)->first()?->warehouse_id,
            'status' => S::Pending,
            'created_at' => now(),
        ])->save();
        $this->event($shipment, 'created', null, $actor);

        return $shipment;
    }

    /** Called by OrderStateMachine inside its transaction. */
    public function syncWithOrder(Order $order, OrderStatus $to, ?User $actor, ?string $reason): void
    {
        $target = self::FOLLOWS[$to->value] ?? null;
        if ($target === null) {
            return;
        }

        $shipment = Shipment::query()->where('order_id', $order->id)->lockForUpdate()->first() ?? $this->openFor($order, null);
        $status = S::from($target);
        $shipment->forceFill(array_merge(
            ['status' => $status],
            $status === S::OutForDelivery ? ['shipped_at' => now()] : [],
            $status === S::Delivered ? ['delivered_at' => now()] : [],
        ))->save();
        $this->event($shipment, $target, $reason, $actor);
    }

    /** Tracking number, notes and failed delivery attempts: recorded, no status change. */
    public function addNote(Shipment $shipment, string $type, ?string $note, ?string $tracking, User $staff): Shipment
    {
        return DB::transaction(function () use ($shipment, $type, $note, $tracking, $staff): Shipment {
            $shipment = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            if ($tracking !== null) {
                $shipment->forceFill(['tracking_number' => $tracking])->save();
            }
            $this->event($shipment, $type, $note ?? ($tracking !== null ? "tracking: {$tracking}" : null), $staff);

            return $shipment;
        });
    }

    /**
     * D-64, D-111: the refused shipment is back and inspected. Only the sound quantity of each line returns to stock,
     * into the warehouse it was reserved from; the rest is noted as damaged. Once per shipment.
     *
     * @param  array<int, int>  $soundQuantities  order_item_id => sound quantity (missing = all sound)
     */
    public function returnToWarehouse(Shipment $shipment, array $soundQuantities, ?string $note, User $staff): Shipment
    {
        $shipment = DB::transaction(function () use ($shipment, $soundQuantities, $note, $staff): Shipment {
            $shipment = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            if ($shipment->status !== S::Refused) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'shipping.not_refused');
            }

            /** @var Order $order */
            $order = Order::query()->findOrFail($shipment->order_id);
            $items = OrderItem::query()->where('order_id', $order->id)->get()->keyBy('id');
            foreach (array_keys($soundQuantities) as $itemId) {
                if (! $items->has($itemId)) {
                    throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['items' => [__('shipping.item_not_in_order')]]);
                }
            }

            $warehouses = $this->reservations($order)->pluck('warehouse_id', 'order_item_id');
            $damaged = [];
            foreach ($items as $item) {
                $sound = $soundQuantities[$item->id] ?? $item->quantity;
                if ($sound < 0 || $sound > $item->quantity) {
                    throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['items' => [__('shipping.sound_quantity_range', ['max' => $item->quantity])]]);
                }
                if ($sound > 0) {
                    $warehouse = Warehouse::query()->findOrFail($warehouses[$item->id] ?? $shipment->warehouse_id);
                    $this->stock->restock(Product::query()->findOrFail($item->product_id), $warehouse, $sound, MovementType::RefusedReturn,
                        'shipment', $shipment->id, $note, "refused:{$shipment->id}:{$item->id}");
                }
                if ($sound < $item->quantity) {
                    $damaged[] = "{$item->sku} x".($item->quantity - $sound);
                }
            }

            $shipment->forceFill(['status' => S::ReturnedToWarehouse])->save();
            $text = trim(($note ?? '').($damaged === [] ? '' : ' | damaged: '.implode(', ', $damaged)));
            $this->event($shipment, 'returned_to_warehouse', $text === '' ? null : $text, $staff);

            return $shipment;
        });

        $this->audit->record('shipments.returned_to_warehouse', $shipment, after: ['sound' => $soundQuantities], actor: $staff);

        return $shipment;
    }

    /** @return Collection<int, StockReservation> */
    private function reservations(Order $order): Collection
    {
        return StockReservation::query()
            ->whereIn('order_item_id', OrderItem::query()->where('order_id', $order->id)->pluck('id'))
            ->orderBy('id')->get();
    }

    private function event(Shipment $shipment, string $type, ?string $note, ?User $actor): void
    {
        DB::table('shipment_events')->insert([
            'shipment_id' => $shipment->id, 'event_type' => $type, 'note' => $note === null ? null : mb_substr($note, 0, 500),
            'created_by' => $actor?->id, 'occurred_at' => now(), 'created_at' => now(),
        ]);
    }
}
