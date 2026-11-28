<?php

namespace Modules\Orders\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\ShipmentService;

/**
 * The customer's view of an order, built from the snapshots only (P13). Never the marketer, the attribution or any
 * commission field (those belong to the administration and, without customer data, to the marketer).
 */
class OrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Order $order */
        $order = $this->resource;
        $money = fn (mixed $amount) => ['amount' => (string) $amount, 'currency' => $order->currency];
        $address = $order->relationLoaded('orderAddressSnapshots') ? $order->orderAddressSnapshots->first() : null;

        return [
            'id' => $order->public_id,
            'status' => $order->status->value,
            'payment_method' => $order->payment_method->value,
            'currency' => $order->currency,
            'items' => $order->orderItems->sortBy('id')->map(fn (OrderItem $i) => [
                // Internal line id, needed to review the line (POST /order-items/{id}/review).
                'id' => $i->id,
                'product_id' => $i->product?->public_id,
                'name' => $i->product_name,
                'sku' => $i->sku,
                'unit_price' => $money($i->unit_price),
                'quantity' => $i->quantity,
                'line_total' => $money($i->line_total),
            ])->values()->all(),
            'items_subtotal' => $money($order->items_subtotal),
            'discount_amount' => $money($order->discount_amount),
            'delivery_fee' => $money($order->delivery_fee),
            'grand_total' => $money($order->grand_total),
            'delivery_address' => $address === null ? null : [
                'recipient_name' => $address->recipient_name,
                'phone' => $address->phone,
                'city' => $address->city,
                'area' => $address->area,
                'address_line' => $address->address_line,
                'landmark' => $address->landmark,
            ],
            // Tracking for the customer: status steps only, no staff notes or names (P15).
            'shipment' => ($shipment = Shipment::query()->where('order_id', $order->id)->first()) === null ? null : [
                'status' => $shipment->status->value,
                'tracking_number' => $shipment->tracking_number,
                'shipped_at' => $shipment->shipped_at?->toIso8601String(),
                'delivered_at' => $shipment->delivered_at?->toIso8601String(),
                'steps' => $shipment->shipmentEvents()->whereNotIn('event_type', ShipmentService::NOTE_EVENTS)->orderBy('id')->get(['event_type', 'occurred_at'])
                    ->map(fn ($e) => ['status' => $e->event_type, 'at' => $e->occurred_at->toIso8601String()])->all(),
            ],
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'return_window_ends_at' => $order->return_window_ends_at?->toIso8601String(), // returns go through support (D-68)
            'can_cancel' => $order->status->value === 'confirmed' || $order->status->value === 'pending_payment',
            'placed_at' => $order->placed_at->toIso8601String(),
        ];
    }
}
