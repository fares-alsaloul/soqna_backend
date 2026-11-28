<?php

namespace Modules\Payments\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Files\Enums\PrivateFilePurpose;
use Modules\Files\Models\PrivateFile;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Models\Order;
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Enums\RefundMethod;
use Modules\Payments\Enums\RefundStatus;
use Modules\Payments\Events\RefundCompleted;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Modules\Returns\Enums\ReturnRequestStatus;
use Modules\Returns\Models\ReturnRequest;
use Modules\Returns\Services\ReturnService;

/**
 * Refunds (P15). There is no payment gateway (D-87): every refund is paid by hand, in cash for COD (D-53) or by a
 * manual transfer for wallet-transfer orders (D-105), then completed by finance with its reference and proof.
 *
 * - Created automatically when a return is received (amount from the price snapshot, D-109) or a paid order is
 *   cancelled; staff may also record one by decision (D-30). Each has a unique idempotency key, so the same
 *   refund is never created twice.
 * - Never more than what is still refundable on the payment. Completing updates the payment (partially_refunded or
 *   refunded), marks the return refunded and closes its disputes (D-112), and announces RefundCompleted.
 */
class RefundService
{
    private const PROOF_DISK = 'local';

    public function __construct(private readonly AuditLogger $audit) {}

    /** Called inside the return's receive transaction. */
    public function createForReturn(ReturnRequest $return, string $amount, User $staff): ?Refund
    {
        $payment = Payment::query()->where('order_id', $return->order_id)->lockForUpdate()->firstOrFail();

        return $this->create($payment, $amount, $return, "return:{$return->id}", 'return '.$return->public_id, $staff);
    }

    /** Called by the order state machine inside its transaction when a paid order is cancelled. */
    public function createForCancellation(Order $order, ?User $actor): ?Refund
    {
        $payment = Payment::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($payment === null || ! in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
            return null;
        }

        return $this->create($payment, $this->refundable($payment), null, "cancel:{$order->id}", 'order cancelled', $actor);
    }

    /** POST /admin/refunds: a refund by decision (D-30), with the caller's Idempotency-Key. */
    public function record(Payment $payment, string $amount, ?RefundMethod $method, ?string $notes, string $idempotencyKey, User $staff): Refund
    {
        $key = 'manual:'.hash('sha256', $payment->id.':'.$idempotencyKey);
        $existing = Refund::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            if (bccomp((string) $existing->amount, $amount, 2) !== 0) {
                throw ApiException::fromCode(ErrorCode::DuplicateRequest);
            }

            return $existing;
        }

        try {
            $refund = DB::transaction(function () use ($payment, $amount, $method, $notes, $key, $staff): Refund {
                $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

                return $this->create($payment, $amount, null, $key, $notes, $staff, $method)
                    ?? throw new ApiException(ErrorCode::ConflictState->value, 409, 'payments.nothing_to_refund');
            });
        } catch (QueryException $e) {
            return Refund::query()->where('idempotency_key', $key)->first() ?? throw $e; // a parallel request won
        }

        return $refund;
    }

    public function complete(Refund $refund, ?string $reference, ?UploadedFile $proof, ?string $notes, User $staff): Refund
    {
        $stored = null;

        try {
            $refund = DB::transaction(function () use ($refund, $reference, $proof, $notes, $staff, &$stored): Refund {
                $refund = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
                if ($refund->status !== RefundStatus::Pending) {
                    throw new ApiException(ErrorCode::ConflictState->value, 409, 'payments.refund_not_pending');
                }
                $payment = Payment::query()->whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();

                $refund->forceFill([
                    'status' => RefundStatus::Completed,
                    'reference_number' => $reference,
                    'proof_file_id' => $proof === null ? null : $this->storeProof($proof, $staff, $stored)->id,
                    'processed_by' => $staff->id,
                    'processed_at' => now(),
                    'notes' => $notes ?? $refund->notes,
                ])->save();

                $completed = (string) Refund::query()->where('payment_id', $payment->id)->where('status', RefundStatus::Completed)->sum('amount');
                $from = $payment->status;
                $to = bccomp($completed, (string) $payment->amount, 2) >= 0 ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded;
                if ($from !== $to) {
                    $payment->forceFill(['status' => $to])->save();
                    DB::table('payment_status_history')->insert([
                        'payment_id' => $payment->id, 'from_status' => $from->value, 'to_status' => $to->value,
                        'actor_id' => $staff->id, 'attempt_id' => null, 'reason' => "refund {$refund->public_id}", 'created_at' => now(),
                    ]);
                }

                if ($refund->return_id !== null) {
                    $return = ReturnRequest::query()->whereKey($refund->return_id)->lockForUpdate()->firstOrFail();
                    $return->forceFill(['status' => ReturnRequestStatus::Refunded])->save();
                    app(ReturnService::class)->closeDisputes($return, $staff, "refunded: {$refund->public_id}"); // D-112
                }

                return $refund;
            });
        } catch (\Throwable $e) {
            if ($stored !== null) {
                Storage::disk(self::PROOF_DISK)->delete($stored);
            }
            throw $e;
        }

        $this->audit->record('refunds.completed', $refund, after: ['amount' => (string) $refund->amount, 'currency' => $refund->currency, 'reference_number' => $reference], actor: $staff);
        RefundCompleted::dispatch($refund);

        return $refund;
    }

    /** What the payment can still give back: paid amount − every refund created (pending or completed). */
    public function refundable(Payment $payment): string
    {
        $taken = (string) Refund::query()->where('payment_id', $payment->id)->sum('amount');

        return bcsub((string) $payment->amount, $taken, 2);
    }

    private function create(Payment $payment, string $amount, ?ReturnRequest $return, string $key, ?string $notes, ?User $actor, ?RefundMethod $method = null): ?Refund
    {
        if (Refund::query()->where('idempotency_key', $key)->exists()) {
            return null; // already created for this return or cancellation
        }
        if (! in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
            return null; // nothing was paid (e.g. COD refused before collection): nothing to give back
        }
        $refundable = $this->refundable($payment);
        if (bccomp($amount, '0', 2) <= 0 || bccomp($refundable, '0', 2) <= 0) {
            return null;
        }
        if (bccomp($amount, $refundable, 2) > 0) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'amount' => [__('payments.refund_above_refundable', ['max' => $refundable.' '.$payment->currency])],
            ]);
        }

        $refund = new Refund;
        $refund->forceFill([
            'payment_id' => $payment->id,
            'return_id' => $return?->id,
            'currency' => $payment->currency,
            'amount' => $amount,
            // Cash for COD (D-53); a manual transfer back for wallet-transfer orders (D-105).
            'method' => $method ?? ($payment->method->value === OrderPaymentMethod::Cod->value ? RefundMethod::Cash : RefundMethod::ManualTransfer),
            'status' => RefundStatus::Pending,
            'notes' => $notes === null ? null : Str::limit($notes, 500, ''),
            'idempotency_key' => $key,
        ])->save();

        $this->audit->record('refunds.created', $refund, after: ['amount' => $amount, 'currency' => $payment->currency, 'key' => $key], actor: $actor);

        return $refund;
    }

    /** @param-out string $stored */
    private function storeProof(UploadedFile $file, User $staff, ?string &$stored): PrivateFile
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $path = 'refund-proofs/'.Str::lower((string) Str::ulid()).'.'.match ($mime) {
            'application/pdf' => 'pdf', 'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg',
        };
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
            'uploaded_by' => $staff->id,
        ])->save();

        return $private;
    }
}
