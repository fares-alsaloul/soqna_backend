<?php

namespace Modules\Orders\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Inventory\Enums\StockReservationStatus;
use Modules\Inventory\Models\StockReservation;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus as S;
use Modules\Orders\Events\OrderCancelled;
use Modules\Orders\Events\OrderDelivered;
use Modules\Orders\Events\OrderStatusChanged;
use Modules\Orders\Models\Order;
use Modules\Payments\Services\PaymentService;
use Modules\Payments\Services\RefundService;
use Modules\Settings\Services\StoreSettings;
use Modules\Shipping\Services\ShipmentService;

/**
 * The only way an order changes status (state machine §4, docs/spec/03-state-machines.md).
 *
 * Only the allowed transitions; each one is recorded in order_status_history (actor, reason, time), audited when a
 * staff member acts, and announced with OrderStatusChanged after commit. Stock follows D-64: cancelling releases
 * the reservations; leaving for delivery (shipped) deducts them. Cancelling or refusing voids an unpaid payment (P14). A marketer is never an actor here: marketers reach
 * orders only as customers of their own orders.
 */
class OrderStateMachine
{
    /** @var array<string, list<string>> from => allowed targets */
    public const TRANSITIONS = [
        'pending_payment' => ['confirmed', 'cancelled'],
        'confirmed' => ['preparing', 'cancelled'],
        'preparing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered', 'delivery_refused'],
        'delivered' => [],
        'cancelled' => [],
        'delivery_refused' => [],
    ];

    public function __construct(
        private readonly StockService $stock,
        private readonly AuditLogger $audit,
        private readonly StoreSettings $settings,
        private readonly PaymentService $payments,
        private readonly ShipmentService $shipments,
    ) {}

    public function canTransition(Order $order, S $to): bool
    {
        return in_array($to->value, self::TRANSITIONS[$order->status->value], true);
    }

    public function transition(Order $order, S $to, ?User $actor, ?string $reason = null, bool $byStaff = false): Order
    {
        $from = null;

        $order = DB::transaction(function () use ($order, $to, $actor, $reason, &$from): Order {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $order->status;

            if (! $this->canTransition($order, $to)) {
                throw $to === S::Cancelled
                    ? new ApiException('ORDER_NOT_CANCELLABLE', 409, 'orders.not_cancellable')
                    : new ApiException(ErrorCode::ConflictState->value, 409, 'orders.transition_not_allowed', ['from' => $from->value, 'to' => $to->value]);
            }

            $this->guard($order, $to);

            match ($to) {
                S::Cancelled => $this->releaseStock($order),
                // D-53: refusal ends the order with no commission; the goods come back through inspection (P15).
                S::DeliveryRefused => null,
                S::Shipped => $this->deductStock($order),
                default => null,
            };
            if ($to === S::Cancelled || $to === S::DeliveryRefused) {
                $this->payments->voidFor($order, $actor, $reason);
            }
            if ($to === S::Cancelled) {
                app(RefundService::class)->createForCancellation($order, $actor); // a paid order gives its money back (P15)
            }

            $order->forceFill(array_merge(
                ['status' => $to],
                $to === S::Cancelled ? ['cancelled_at' => now(), 'cancelled_by' => $actor?->id, 'cancellation_reason' => $reason] : [],
                $to === S::Delivered ? $this->returnWindow() : [],
            ))->save();

            DB::table('order_status_history')->insert([
                'order_id' => $order->id, 'from_status' => $from->value, 'to_status' => $to->value,
                'actor_id' => $actor?->id, 'reason' => $reason, 'created_at' => now(),
            ]);
            $this->shipments->syncWithOrder($order, $to, $actor, $reason); // the shipment follows the order (P15)

            return $order;
        });

        if ($byStaff) {
            $this->audit->record('orders.status_changed', $order, before: ['status' => $from?->value], after: ['status' => $to->value, 'reason' => $reason], actor: $actor);
        }
        OrderStatusChanged::dispatch($order, (string) $from?->value, $to->value);
        match ($to) {
            S::Delivered => OrderDelivered::dispatch($order),
            S::Cancelled => OrderCancelled::dispatch($order, $reason),
            default => null,
        };

        return $order;
    }

    /** D-63, BR-143: the optional confirmation call with the customer before preparing a COD order. */
    public function recordCustomerConfirmation(Order $order, User $staff): Order
    {
        $order = DB::transaction(function () use ($order, $staff): Order {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== S::Confirmed || $order->customer_confirmed_at !== null) {
                throw ApiException::fromCode(ErrorCode::ConflictState);
            }
            $order->forceFill(['customer_confirmed_by' => $staff->id, 'customer_confirmed_at' => now()])->save();

            return $order;
        });

        $this->audit->record('orders.customer_confirmed', $order, actor: $staff);

        return $order;
    }

    /**
     * D-108: the return window starts at delivery and is stored on the order, so changing the setting later never
     * moves it. Unset setting = no window (it ends at delivery).
     *
     * @return array{delivered_at: Carbon, return_window_ends_at: Carbon}
     */
    private function returnWindow(): array
    {
        $now = now();
        $days = $this->settings->int('commissions.return_period_days');

        return ['delivered_at' => $now, 'return_window_ends_at' => $now->copy()->addDays(max(0, $days ?? 0))];
    }

    public function confirmationRequired(Order $order): bool
    {
        return $order->payment_method === OrderPaymentMethod::Cod && $this->settings->raw('orders.cod_confirmation_enabled') === true;
    }

    private function guard(Order $order, S $to): void
    {
        if ($to === S::Preparing && $this->confirmationRequired($order) && $order->customer_confirmed_at === null) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'orders.customer_confirmation_required');
        }
    }

    private function releaseStock(Order $order): void
    {
        foreach ($this->reservations($order) as $reservation) {
            if ($reservation->status === StockReservationStatus::Active) {
                $this->stock->release($reservation);
            }
        }
    }

    private function deductStock(Order $order): void
    {
        foreach ($this->reservations($order) as $reservation) {
            $this->stock->commit($reservation); // D-64: final deduction when the shipment leaves
        }
    }

    /** @return iterable<StockReservation> */
    private function reservations(Order $order): iterable
    {
        return StockReservation::query()
            ->whereIn('order_item_id', DB::table('order_items')->where('order_id', $order->id)->pluck('id'))
            ->orderBy('id')
            ->get();
    }
}
