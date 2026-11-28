<?php

namespace Modules\Payments\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Events\OrderPaid;
use Modules\Payments\Models\Payment;

/**
 * The order's payment (P14, D-87). One payment per order, opened with the order.
 *
 * - COD: "payment confirmed" = the collection recorded in the panel at handover (D-53). It marks the payment paid
 *   and the order delivered in one transaction (D-107), then announces OrderPaid (commission Pending in P16, D-95).
 * - Wallet transfer: paid only through a verified transfer attempt (D-92, batch 3).
 * - Cancelling or refusing an unpaid order voids its payment. No automatic gateway exists (D-87).
 */
class PaymentService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Called inside the checkout transaction: the payment always exists with its order. */
    public function openFor(Order $order, ?User $actor): Payment
    {
        $payment = new Payment;
        $payment->forceFill([
            'order_id' => $order->id,
            'method' => $order->payment_method->value,
            'status' => PaymentStatus::Pending,
            'currency' => $order->currency,
            'amount' => $order->grand_total,
            'created_at' => now(),
        ])->save();
        $this->history($payment, null, PaymentStatus::Pending, $actor, 'order_placed');

        return $payment;
    }

    /** Called by the order state machine (already in its transaction) when an order is cancelled or refused. */
    public function voidFor(Order $order, ?User $actor, ?string $reason): void
    {
        $payment = Payment::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($payment === null || ! in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::PendingVerification], true)) {
            return; // nothing to void; a paid payment is refunded by hand (P15, D-105)
        }
        $from = $payment->status;
        $payment->forceFill(['status' => PaymentStatus::Voided])->save();
        $this->history($payment, $from, PaymentStatus::Voided, $actor, $reason);
    }

    /**
     * POST /admin/orders/{orderId}/cod-collection. The same Idempotency-Key with the same amount returns the first
     * result; with another amount it is DUPLICATE_REQUEST.
     *
     * @return array{payment: Payment, replayed: bool}
     */
    public function recordCodCollection(Order $order, string $amount, ?Carbon $collectedAt, User $staff, string $idempotencyKey): array
    {
        $key = hash('sha256', 'cod:'.$order->id.':'.$idempotencyKey);
        $replayed = false;

        $payment = DB::transaction(function () use ($order, $amount, $collectedAt, $staff, $key, &$replayed): Payment {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $payment = Payment::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();

            if ($payment->idempotency_key === $key) {
                if (bccomp((string) $payment->collected_amount, $amount, 2) !== 0) {
                    throw ApiException::fromCode(ErrorCode::DuplicateRequest);
                }
                $replayed = true;

                return $payment;
            }
            if ($order->payment_method !== OrderPaymentMethod::Cod) {
                throw new ApiException('PAYMENT_METHOD_NOT_AVAILABLE', 422, 'payments.not_cod');
            }
            if ($payment->status === PaymentStatus::Paid) {
                throw new ApiException('PAYMENT_ALREADY_PAID', 409, 'payments.already_paid');
            }
            if ($payment->status !== PaymentStatus::Pending || $order->status !== OrderStatus::Shipped) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'payments.collection_requires_shipped');
            }
            if (bccomp($amount, (string) $order->grand_total, 2) !== 0) {
                throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                    'amount' => [__('payments.collected_amount_mismatch', ['total' => $order->grand_total.' '.$order->currency])],
                ]);
            }

            $at = $collectedAt ?? now();
            $payment->forceFill([
                'status' => PaymentStatus::Paid,
                'collected_amount' => $amount,
                'collected_by' => $staff->id,
                'collected_at' => $at,
                'paid_at' => $at,
                'idempotency_key' => $key,
            ])->save();
            $this->history($payment, PaymentStatus::Pending, PaymentStatus::Paid, $staff, 'cod_collected');

            // D-107: collection happens at handover, so the order is delivered in the same transaction.
            app(OrderStateMachine::class)->transition($order, OrderStatus::Delivered, $staff, 'cod_collected', byStaff: true);

            return $payment;
        });

        if (! $replayed) {
            $this->audit->record('payments.cod_collected', $payment, after: [
                'order' => $order->public_id, 'amount' => (string) $payment->collected_amount, 'currency' => $payment->currency,
                'collected_at' => $payment->collected_at?->toIso8601String(),
            ], actor: $staff);
            OrderPaid::dispatch($order->refresh(), $payment);
        }
        // A replay announces nothing again (one OrderPaid per payment). If creating the commissions failed after
        // the first announcement, the hourly commissions:repair-missing creates them (F-01, P26).

        return ['payment' => $payment, 'replayed' => $replayed];
    }

    private function history(Payment $payment, ?PaymentStatus $from, PaymentStatus $to, ?User $actor, ?string $reason): void
    {
        DB::table('payment_status_history')->insert([
            'payment_id' => $payment->id, 'from_status' => $from?->value, 'to_status' => $to->value,
            'actor_id' => $actor?->id, 'attempt_id' => null, 'reason' => $reason, 'created_at' => now(),
        ]);
    }
}
