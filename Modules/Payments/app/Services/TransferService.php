<?php

namespace Modules\Payments\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Files\Enums\PrivateFilePurpose;
use Modules\Files\Models\PrivateFile;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Enums\PaymentTransferAttemptStatus as AttemptStatus;
use Modules\Payments\Events\OrderPaid;
use Modules\Payments\Events\TransferRejected;
use Modules\Payments\Events\TransferSubmitted;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Models\PaymentTransferAttempt;
use Modules\Settings\Services\StoreSettings;
use Throwable;

/**
 * Manual wallet transfer (D-92, D-100 to D-106).
 *
 * The customer submits the reference number and a proof: the payment becomes pending_verification. The proof is
 * NOT payment confirmation. An authorised staff member verifies only after the full amount actually arrived
 * (D-103): the attempt is verified, the payment paid and the order confirmed in one transaction, then OrderPaid.
 * A rejection needs a reason and sends the payment back to pending, so the customer may submit again within the
 * window and the attempt limit (D-101). At most one attempt under review and one verified per payment (DB guards).
 */
class TransferService
{
    private const PROOF_DISK = 'local';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly StoreSettings $settings,
        private readonly ReceivingWalletService $wallets,
    ) {}

    /** D-100: the order's submission deadline, or null while the setting is unset. */
    public function submissionDeadline(Order $order): ?CarbonInterface
    {
        $minutes = $this->settings->int('payments.transfer_submission_minutes');

        return $minutes === null ? null : $order->placed_at->copy()->addMinutes($minutes);
    }

    /** D-101: attempts per order, or null for no limit. */
    public function maxAttempts(): ?int
    {
        $value = $this->settings->raw('payments.transfer_resubmission');

        return is_array($value) && is_numeric($value['max_attempts'] ?? null) ? (int) $value['max_attempts'] : null;
    }

    public function submit(Order $order, User $customer, PaymentReceivingWallet $wallet, string $reference, UploadedFile $proof, ?string $claimedAmount): PaymentTransferAttempt
    {
        $stored = null;

        try {
            $attempt = DB::transaction(function () use ($order, $customer, $wallet, $reference, $proof, $claimedAmount, &$stored): PaymentTransferAttempt {
                $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $payment = Payment::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();
                $this->assertCanSubmit($order, $payment, $wallet);

                $file = $this->storeProof($customer, $proof, $stored);
                $attempt = new PaymentTransferAttempt;
                $attempt->forceFill([
                    'payment_id' => $payment->id,
                    'wallet_id' => $wallet->id,
                    // DD-15: the wallet as the customer saw it; later wallet edits never change this.
                    'wallet_type_snapshot' => $wallet->wallet_type,
                    'wallet_number_snapshot' => $wallet->wallet_number,
                    'holder_name_snapshot' => $wallet->holder_name,
                    'reference_number' => $reference,
                    'proof_file_id' => $file->id,
                    'currency' => $payment->currency,
                    'expected_amount' => $payment->amount,
                    'claimed_amount' => $claimedAmount,
                    'status' => AttemptStatus::PendingVerification,
                    'submitted_by' => $customer->id,
                    'submitted_at' => now(),
                ])->save();

                $payment->forceFill(['status' => PaymentStatus::PendingVerification])->save();
                $this->history($payment, PaymentStatus::Pending, PaymentStatus::PendingVerification, $customer, $attempt, 'transfer_submitted');

                return $attempt;
            });
        } catch (QueryException $e) {
            $this->forget($stored);
            if (PaymentTransferAttempt::query()->whereHas('payment', fn ($q) => $q->where('order_id', $order->id))->where('status', AttemptStatus::PendingVerification)->exists()) {
                throw new ApiException('TRANSFER_ALREADY_UNDER_REVIEW', 409, 'payments.transfer_under_review');
            }
            throw $e;
        } catch (Throwable $e) {
            $this->forget($stored);
            throw $e;
        }

        $this->audit->record('payments.transfer_submitted', $attempt, after: ['order' => $order->public_id, 'wallet_id' => $wallet->id, 'reference_number' => $reference], actor: $customer);
        TransferSubmitted::dispatch($attempt);

        return $attempt;
    }

    /**
     * Verify after confirming the funds actually arrived. A shortfall cannot be verified (reject it instead); a
     * surplus is recorded for a manual refund (D-103).
     *
     * @return array{attempt: PaymentTransferAttempt, surplus: ?string}
     */
    public function verify(PaymentTransferAttempt $attempt, string $receivedAmount, User $staff): array
    {
        $surplus = null;
        $order = null;

        $attempt = DB::transaction(function () use ($attempt, $receivedAmount, $staff, &$surplus, &$order): PaymentTransferAttempt {
            [$attempt, $payment, $order] = $this->lockForReview($attempt, $staff);
            if ($order->status !== OrderStatus::PendingPayment) {
                // e.g. cancelled after the window closed while the proof waited: handled by hand (refund, P15).
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'payments.order_not_awaiting_payment');
            }

            $comparison = bccomp($receivedAmount, (string) $payment->amount, 2);
            if ($comparison < 0) {
                throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                    'received_amount' => [__('payments.received_amount_short', ['total' => $payment->amount.' '.$payment->currency])],
                ]);
            }
            if ($comparison > 0) {
                $surplus = bcsub($receivedAmount, (string) $payment->amount, 2);
            }

            $attempt->forceFill(['status' => AttemptStatus::Verified, 'reviewed_by' => $staff->id, 'reviewed_at' => now()])->save();
            $payment->forceFill(['status' => PaymentStatus::Paid, 'paid_at' => now()])->save();
            $this->history($payment, PaymentStatus::PendingVerification, PaymentStatus::Paid, $staff, $attempt,
                $surplus === null ? 'transfer_verified' : "transfer_verified; surplus {$surplus} {$payment->currency} to refund by hand");

            app(OrderStateMachine::class)->transition($order, OrderStatus::Confirmed, $staff, 'transfer_verified', byStaff: true);

            return $attempt;
        });

        $this->audit->record('payments.transfer_verified', $attempt, after: ['received_amount' => $receivedAmount, 'currency' => $attempt->currency], actor: $staff,
            meta: $surplus === null ? [] : ['surplus' => $surplus]);
        /** @var Order $order */
        OrderPaid::dispatch($order->refresh(), Payment::query()->findOrFail($attempt->payment_id));

        return ['attempt' => $attempt, 'surplus' => $surplus];
    }

    public function reject(PaymentTransferAttempt $attempt, string $reason, User $staff): PaymentTransferAttempt
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new ApiException('TRANSFER_REJECTION_REASON_REQUIRED', 422, 'payments.rejection_reason_required');
        }

        $attempt = DB::transaction(function () use ($attempt, $reason, $staff): PaymentTransferAttempt {
            [$attempt, $payment] = $this->lockForReview($attempt, $staff);

            $attempt->forceFill(['status' => AttemptStatus::Rejected, 'reviewed_by' => $staff->id, 'reviewed_at' => now(), 'rejection_reason' => $reason])->save();
            $payment->forceFill(['status' => PaymentStatus::Pending])->save();
            $this->history($payment, PaymentStatus::PendingVerification, PaymentStatus::Pending, $staff, $attempt, $reason);

            return $attempt;
        });

        $this->audit->record('payments.transfer_rejected', $attempt, actor: $staff, meta: ['reason' => $reason]);
        TransferRejected::dispatch($attempt);

        return $attempt;
    }

    /**
     * D-100: cancels wallet-transfer orders whose submission window ended with nothing submitted, and frees their
     * stock. An order whose proof is under review is never touched (no review deadline). Returns the count.
     */
    public function expireOverdue(): int
    {
        $minutes = $this->settings->int('payments.transfer_submission_minutes');
        if ($minutes === null) {
            return 0; // unset = no deadline
        }

        $candidates = Order::query()
            ->where('payment_method', OrderPaymentMethod::WalletTransfer)
            ->where('status', OrderStatus::PendingPayment)
            ->where('placed_at', '<', now()->subMinutes($minutes))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('payments as p')->whereColumn('p.order_id', 'orders.id')->where('p.status', PaymentStatus::Pending->value))
            ->orderBy('id')->limit(500)->pluck('id');

        $expired = 0;
        foreach ($candidates as $orderId) {
            $done = DB::transaction(function () use ($orderId, $minutes): bool {
                // Same lock order as submit(): order, then payment. A submission that won the race wins.
                $order = Order::query()->whereKey($orderId)->lockForUpdate()->firstOrFail();
                $payment = Payment::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();
                if ($order->status !== OrderStatus::PendingPayment || $payment->status !== PaymentStatus::Pending
                    || $order->placed_at->copy()->addMinutes($minutes)->isFuture()) {
                    return false;
                }

                $payment->forceFill(['status' => PaymentStatus::Expired])->save();
                DB::table('payment_status_history')->insert([
                    'payment_id' => $payment->id, 'from_status' => PaymentStatus::Pending->value, 'to_status' => PaymentStatus::Expired->value,
                    'actor_id' => null, 'attempt_id' => null, 'reason' => 'transfer_window_expired', 'created_at' => now(),
                ]);
                // Releases the reservations (D-64) and records the history; the payment is already expired.
                app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'transfer_window_expired');

                return true;
            });

            if ($done) {
                $expired++;
                $this->audit->record('payments.transfer_window_expired', Order::query()->findOrFail($orderId), meta: ['minutes' => $minutes]);
            }
        }

        return $expired;
    }

    /** Another submitted attempt with the same wallet and reference number: a hint for the reviewer, not a block. */
    public function referenceUsedElsewhere(PaymentTransferAttempt $attempt): bool
    {
        return PaymentTransferAttempt::query()
            ->where('wallet_id', $attempt->wallet_id)->where('reference_number', $attempt->reference_number)
            ->where('id', '!=', $attempt->id)->where('status', '!=', AttemptStatus::Rejected)
            ->exists();
    }

    private function assertCanSubmit(Order $order, Payment $payment, PaymentReceivingWallet $wallet): void
    {
        if ($order->payment_method !== OrderPaymentMethod::WalletTransfer) {
            throw new ApiException('PAYMENT_METHOD_NOT_AVAILABLE', 422, 'payments.not_wallet_transfer');
        }
        if ($payment->status === PaymentStatus::Paid) {
            throw new ApiException('PAYMENT_ALREADY_PAID', 409, 'payments.already_paid');
        }
        if ($payment->status === PaymentStatus::PendingVerification) {
            throw new ApiException('TRANSFER_ALREADY_UNDER_REVIEW', 409, 'payments.transfer_under_review');
        }
        if ($order->status !== OrderStatus::PendingPayment || $payment->status !== PaymentStatus::Pending) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'payments.order_not_awaiting_payment');
        }
        $deadline = $this->submissionDeadline($order);
        if ($deadline !== null && now()->greaterThan($deadline)) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'payments.submission_window_closed');
        }
        $max = $this->maxAttempts();
        if ($max !== null && PaymentTransferAttempt::query()->where('payment_id', $payment->id)->count() >= $max) {
            throw new ApiException('TRANSFER_RESUBMISSION_NOT_ALLOWED', 409, 'payments.resubmission_not_allowed', ['max' => $max]);
        }
        $accepts = $this->wallets->activeFor($order->currency)->whereKey($wallet->id)->exists();
        if (! $accepts) {
            throw new ApiException('RECEIVING_WALLET_INACTIVE', 422, 'payments.receiving_wallet_inactive');
        }
    }

    /** @return array{0: PaymentTransferAttempt, 1: Payment, 2: Order} */
    private function lockForReview(PaymentTransferAttempt $attempt, User $staff): array
    {
        $attempt = PaymentTransferAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
        $payment = Payment::query()->whereKey($attempt->payment_id)->lockForUpdate()->firstOrFail();
        $order = Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();

        if ($attempt->status !== AttemptStatus::PendingVerification) {
            throw new ApiException('TRANSFER_NOT_PENDING', 409, 'payments.transfer_not_pending'); // includes a second verify
        }
        if ($order->user_id === $staff->id) {
            throw ApiException::fromCode(ErrorCode::Forbidden); // separation of duties: never review one's own order
        }

        return [$attempt, $payment, $order];
    }

    /** @param-out string $stored the path written, for clean-up on failure */
    private function storeProof(User $customer, UploadedFile $file, ?string &$stored): PrivateFile
    {
        // Type from the bytes (checked in the controller), not from the client.
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $path = 'payment-proofs/'.Str::lower((string) Str::ulid()).'.'.$extension;
        Storage::disk(self::PROOF_DISK)->put($path, (string) file_get_contents($file->getRealPath()));
        $stored = $path;

        $private = new PrivateFile;
        $private->forceFill([
            'purpose' => PrivateFilePurpose::PaymentTransferProof,
            'disk' => self::PROOF_DISK,
            'path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'mime_type' => $mime,
            'size_bytes' => (int) $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => $customer->id,
            // D-106: kept until the owner sets files.private_retention_days; no automatic deletion before that.
            'delete_after' => null,
        ])->save();

        return $private;
    }

    private function forget(?string $path): void
    {
        if ($path !== null) {
            Storage::disk(self::PROOF_DISK)->delete($path);
        }
    }

    private function history(Payment $payment, PaymentStatus $from, PaymentStatus $to, User $actor, PaymentTransferAttempt $attempt, ?string $reason): void
    {
        DB::table('payment_status_history')->insert([
            'payment_id' => $payment->id, 'from_status' => $from->value, 'to_status' => $to->value,
            'actor_id' => $actor->id, 'attempt_id' => $attempt->id, 'reason' => $reason === null ? null : Str::limit($reason, 500, ''),
            'created_at' => now(),
        ]);
    }
}
