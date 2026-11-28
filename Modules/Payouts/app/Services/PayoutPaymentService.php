<?php

namespace Modules\Payouts\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Models\Commission;
use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Files\Enums\PrivateFilePurpose;
use Modules\Files\Models\PrivateFile;
use Modules\Payouts\Enums\PayoutRequestItemStatus as ItemStatus;
use Modules\Payouts\Enums\PayoutRequestStatus as Status;
use Modules\Payouts\Events\PayoutFailed;
use Modules\Payouts\Events\PayoutPaid;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Settings\Services\StoreSettings;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Services\LedgerService;
use Throwable;

/**
 * Steps 6 to 10: the transfer is made outside the system, then recorded and confirmed here (payouts.pay).
 *
 * - Confirmation needs the reference number and the proof (D-123); only then, in one transaction: the
 *   payout_paid entry (out of reserved), each allocation paid, each commission's paid amount raised by its share,
 *   and a commission becomes Paid only when its whole net is paid (D-15). Then PayoutPaid.
 * - A failed transfer (with a reason) gives the held amount back and frees the allocations (D-15).
 * - Four-eyes (D-124): when payouts.four_eyes is on, whoever approved cannot confirm the payment.
 */
class PayoutPaymentService
{
    private const PROOF_DISK = 'local';

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly CommissionStateMachine $commissions,
        private readonly PayoutReviewService $review,
        private readonly StoreSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function markPaid(PayoutRequest $payout, string $reference, UploadedFile $proof, User $staff): PayoutRequest
    {
        $stored = null;
        $toPaid = [];

        try {
            $payout = DB::transaction(function () use ($payout, $reference, $proof, $staff, &$stored, &$toPaid): PayoutRequest {
                $payout = $this->lockApproved($payout);
                if ($this->settings->raw('payouts.four_eyes') === true && $payout->reviewed_by === $staff->id) {
                    throw new ApiException(ErrorCode::Forbidden->value, 403, 'payouts.four_eyes');
                }

                $file = $this->storeProof($proof, $staff, $stored);
                DB::table('payout_payments')->insert([
                    'payout_request_id' => $payout->id, 'reference_number' => $reference, 'proof_file_id' => $file->id,
                    'currency' => $payout->payout_currency, 'paid_amount' => $payout->net_amount,
                    'paid_by' => $staff->id, 'paid_at' => now(), 'created_at' => now(),
                ]);

                // Step 9: the final entry, out of the reserved balance, once (unique key).
                $this->ledger->post($payout->reseller_profile_id, $payout->wallet_currency, Entry::PayoutPaid, 'reserved', null,
                    (string) $payout->gross_amount, "payout:{$payout->id}:paid", ['payout_request_id' => $payout->id, 'actor' => $staff, 'note' => "reference {$reference}"]);

                $items = DB::table('payout_request_items')->where('payout_request_id', $payout->id)->where('status', ItemStatus::Reserved->value)->orderBy('id')->get();
                foreach ($items as $item) {
                    $commission = Commission::query()->whereKey($item->commission_id)->lockForUpdate()->firstOrFail();
                    $paid = bcadd((string) $commission->paid_amount, (string) $item->amount, 2);
                    if (bccomp($paid, (string) $commission->net_amount, 2) > 0) {
                        throw new \LogicException("Allocation above the net of commission {$commission->id}."); // guarded at allocation (D-15)
                    }
                    $commission->forceFill(['paid_amount' => $paid])->save();
                    if (bccomp($paid, (string) $commission->net_amount, 2) === 0 && $commission->status === CommissionStatus::Available) {
                        $toPaid[] = $commission;
                    }
                }
                DB::table('payout_request_items')->where('payout_request_id', $payout->id)->where('status', ItemStatus::Reserved->value)
                    ->update(['status' => ItemStatus::Paid->value, 'updated_at' => now()]);

                foreach ($toPaid as $commission) {
                    $this->commissions->transition($commission, CommissionStatus::Paid, $staff, "payout {$payout->public_id}", 'payout', $payout->id);
                }

                $payout->forceFill(['status' => Status::Paid, 'paid_at' => now()])->save();

                return $payout;
            });
        } catch (Throwable $e) {
            if ($stored !== null) {
                Storage::disk(self::PROOF_DISK)->delete($stored);
            }
            throw $e;
        }

        $this->audit->record('payouts.paid', $payout, after: ['reference' => $reference, 'net' => (string) $payout->net_amount, 'currency' => $payout->payout_currency], actor: $staff);
        PayoutPaid::dispatch($payout);

        return $payout;
    }

    public function markFailed(PayoutRequest $payout, string $reason, User $staff): PayoutRequest
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['reason' => [__('payouts.reason_required')]]);
        }

        $payout = DB::transaction(function () use ($payout, $reason): PayoutRequest {
            $payout = $this->lockApproved($payout);
            $payout->forceFill(['status' => Status::Failed, 'failed_at' => now(), 'failure_reason' => mb_substr($reason, 0, 500)])->save();
            $this->review->release($payout); // reserved → available, allocations freed

            return $payout;
        });

        $this->audit->record('payouts.failed', $payout, actor: $staff, meta: ['reason' => $reason]);
        PayoutFailed::dispatch($payout);

        return $payout;
    }

    private function lockApproved(PayoutRequest $payout): PayoutRequest
    {
        $payout = PayoutRequest::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
        if ($payout->status !== Status::Approved) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'payouts.not_payable'); // only an approved payout is transferred
        }

        return $payout;
    }

    /** @param-out string $stored */
    private function storeProof(UploadedFile $file, User $staff, ?string &$stored): PrivateFile
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $path = 'payout-proofs/'.Str::lower((string) Str::ulid()).'.'.match ($mime) {
            'application/pdf' => 'pdf', 'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg',
        };
        Storage::disk(self::PROOF_DISK)->put($path, (string) file_get_contents($file->getRealPath()));
        $stored = $path;

        $private = new PrivateFile;
        $private->forceFill([
            'purpose' => PrivateFilePurpose::PayoutTransferProof,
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
