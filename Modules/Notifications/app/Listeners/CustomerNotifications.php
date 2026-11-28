<?php

namespace Modules\Notifications\Listeners;

use Illuminate\Events\Dispatcher;
use Modules\Notifications\Services\Notifier;
use Modules\Orders\Events\OrderPlaced;
use Modules\Orders\Events\OrderStatusChanged;
use Modules\Orders\Models\Order;
use Modules\Payments\Enums\PaymentMethod;
use Modules\Payments\Events\OrderPaid;
use Modules\Payments\Events\RefundCompleted;
use Modules\Payments\Events\TransferRejected;
use Modules\Payments\Models\Payment;

/**
 * What the customer is told about their own order (P18, D-130). Events are dispatched after commit only.
 *
 * - Placed; then preparing, shipped, delivered, cancelled, delivery refused.
 * - "confirmed" after a verified wallet transfer is told as the payment notice, not twice. For COD, payment and
 *   delivery are one moment (D-107): the delivered notice says both, and no separate payment notice is sent.
 * - A rejected transfer proof (with its reason, so the customer can submit again) and a completed refund.
 */
class CustomerNotifications
{
    private const STATUSES = ['preparing', 'shipped', 'delivered', 'cancelled', 'delivery_refused'];

    public function __construct(private readonly Notifier $notifier) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(OrderPlaced::class, [self::class, 'placed']);
        $events->listen(OrderStatusChanged::class, [self::class, 'statusChanged']);
        $events->listen(OrderPaid::class, [self::class, 'paid']);
        $events->listen(TransferRejected::class, [self::class, 'transferRejected']);
        $events->listen(RefundCompleted::class, [self::class, 'refunded']);
    }

    public function placed(OrderPlaced $event): void
    {
        $o = $event->order;
        $this->notifier->notify($o->user_id, 'order_placed', ['order' => self::ref($o), 'total' => self::money($o->grand_total, $o->currency)],
            self::link($o), "order:{$o->id}:placed");
    }

    public function statusChanged(OrderStatusChanged $event): void
    {
        if (! in_array($event->to, self::STATUSES, true)) {
            return;
        }
        $o = $event->order;
        $type = $event->to === 'delivered' && $o->payment_method->value === PaymentMethod::Cod->value ? 'order_delivered_paid' : 'order_status';
        $this->notifier->notify($o->user_id, $type, ['order' => self::ref($o), 'status' => $event->to], self::link($o), "order:{$o->id}:status:{$event->to}");
    }

    /** Wallet transfer verified (D-92). COD needs none: the delivered notice covers it. */
    public function paid(OrderPaid $event): void
    {
        if ($event->payment->method->value !== PaymentMethod::WalletTransfer->value) {
            return;
        }
        $o = $event->order;
        $this->notifier->notify($o->user_id, 'payment_confirmed', ['order' => self::ref($o), 'total' => self::money($event->payment->amount, $o->currency)],
            self::link($o), "order:{$o->id}:paid");
    }

    public function transferRejected(TransferRejected $event): void
    {
        $a = $event->attempt;
        $order = Order::query()->find(Payment::query()->whereKey($a->payment_id)->value('order_id'));
        if ($order === null) {
            return;
        }
        $this->notifier->notify($order->user_id, 'transfer_rejected', ['order' => self::ref($order), 'reason' => (string) $a->rejection_reason],
            self::link($order), "transfer:{$a->id}:rejected");
    }

    public function refunded(RefundCompleted $event): void
    {
        $r = $event->refund;
        $order = Order::query()->find(Payment::query()->whereKey($r->payment_id)->value('order_id'));
        if ($order === null) {
            return;
        }
        $this->notifier->notify($order->user_id, 'refund_completed', ['order' => self::ref($order), 'amount' => self::money($r->amount, $r->currency)],
            self::link($order), "refund:{$r->id}:completed");
    }

    private static function ref(Order $order): string
    {
        return '#'.substr($order->public_id, -8);
    }

    private static function money(mixed $amount, string $currency): string
    {
        return $amount.' '.$currency; // amounts always with their currency
    }

    /** @return array<string, string> */
    private static function link(Order $order): array
    {
        return ['screen' => 'order', 'id' => $order->public_id];
    }
}
