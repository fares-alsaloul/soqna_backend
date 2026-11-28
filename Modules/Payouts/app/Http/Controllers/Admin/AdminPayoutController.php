<?php

namespace Modules\Payouts\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Files\Models\PrivateFile;
use Modules\Payouts\Enums\PayoutRequestStatus;
use Modules\Payouts\Http\Resources\PayoutPresenter;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Payouts\Services\PayoutPaymentService;
use Modules\Payouts\Services\PayoutReviewService;

/**
 * Payouts in the admin panel. payouts.view: list and details (with the account to transfer to, audited);
 * payouts.approve: approve or reject (steps 4 and 5). Finance only; warehouse and store staff never approve.
 */
class AdminPayoutController extends Controller
{
    public function __construct(private readonly PayoutReviewService $review, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['sometimes', Rule::enum(PayoutRequestStatus::class)],
            'currency' => ['sometimes', 'string', 'size:3'],
            'reseller_id' => ['sometimes', 'string', 'size:26'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = PayoutRequest::query()
            ->when(isset($f['status']), fn ($q) => $q->where('status', $f['status']))
            ->when(isset($f['currency']), fn ($q) => $q->where('wallet_currency', strtoupper((string) $f['currency'])))
            ->when(isset($f['reseller_id']), fn ($q) => $q->whereIn('reseller_profile_id',
                DB::table('reseller_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('u.public_id', $f['reseller_id'])->select('p.id')))
            // the queue: processing first, then approved awaiting transfer, oldest first
            ->orderByRaw("FIELD(status, 'processing', 'approved') = 0")->orderByRaw("FIELD(status, 'processing', 'approved')")->orderBy('id')
            ->paginate((int) ($f['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (PayoutRequest $p) => array_merge(PayoutPresenter::present($p, forStaff: true), ['reseller' => $this->reseller($p)])));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** Details with the full account to transfer to; every opening is audited (the details are sensitive). */
    public function show(Request $request, string $payoutId): JsonResponse
    {
        $payout = $this->find($payoutId);
        $account = ResellerPayoutAccount::query()->findOrFail($payout->payout_account_id);
        $this->audit->record('payouts.account_viewed', $payout, actor: $this->staff($request));

        return ApiResponse::success(array_merge(PayoutPresenter::present($payout, withItems: true, forStaff: true), [
            'reseller' => $this->reseller($payout),
            'payout_account' => [
                'method_type' => $account->method_type->value,
                'method_name' => $account->method_name,
                'details' => $account->account_details_encrypted, // decrypted for the transfer only
                'verified_at' => $account->otp_verified_at->toIso8601String(),
            ],
            'payment' => DB::table('payout_payments')->where('payout_request_id', $payout->id)->first(['reference_number', 'paid_amount', 'currency', 'paid_by', 'paid_at']),
        ]));
    }

    public function approve(Request $request, string $payoutId): JsonResponse
    {
        $payout = $this->review->approve($this->find($payoutId), $this->staff($request));

        return ApiResponse::success(PayoutPresenter::present($payout, forStaff: true));
    }

    public function reject(Request $request, string $payoutId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $payout = $this->review->reject($this->find($payoutId), (string) $data['reason'], $this->staff($request));

        return ApiResponse::success(PayoutPresenter::present($payout, forStaff: true));
    }

    /** Steps 6 to 9 (payouts.pay): reference and proof both required (D-123), then paid in one transaction. */
    public function markPaid(Request $request, string $payoutId, PayoutPaymentService $payments): JsonResponse
    {
        $data = $request->validate([
            'reference_number' => ['required', 'string', 'max:100'],
            'proof' => ['required', 'file', 'mimes:jpeg,png,webp,pdf', 'max:5120'],
        ]);
        /** @var UploadedFile $proof */
        $proof = $request->file('proof');
        if (! in_array((new \finfo(FILEINFO_MIME_TYPE))->file($proof->getRealPath()), ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
            throw new ApiException('PROOF_FILE_INVALID', 422, 'files.proof_invalid');
        }

        $payout = $payments->markPaid($this->find($payoutId), trim((string) $data['reference_number']), $proof, $this->staff($request));

        return ApiResponse::success(PayoutPresenter::present($payout, withItems: true, forStaff: true));
    }

    public function markFailed(Request $request, string $payoutId, PayoutPaymentService $payments): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $payout = $payments->markFailed($this->find($payoutId), (string) $data['reason'], $this->staff($request));

        return ApiResponse::success(PayoutPresenter::present($payout, withItems: true, forStaff: true));
    }

    /** A signed link (5 minutes) to the private transfer proof; every opening is audited. */
    public function proof(Request $request, string $payoutId): JsonResponse
    {
        $payout = $this->find($payoutId);
        $fileId = DB::table('payout_payments')->where('payout_request_id', $payout->id)->value('proof_file_id') ?? abort(404);
        $file = PrivateFile::query()->findOrFail($fileId);
        $expiresAt = now()->addMinutes(5);
        $this->audit->record('payouts.proof_viewed', $payout, actor: $this->staff($request));

        return ApiResponse::success(['url' => Storage::disk($file->disk)->temporaryUrl($file->path, $expiresAt), 'mime_type' => $file->mime_type, 'expires_at' => $expiresAt->toIso8601String()]);
    }

    private function find(string $payoutId): PayoutRequest
    {
        return PayoutRequest::query()->where('public_id', $payoutId)->firstOrFail();
    }

    /** @return array{id: ?string, name: ?string} */
    private function reseller(PayoutRequest $payout): array
    {
        $u = DB::table('reseller_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.id', $payout->reseller_profile_id)->first(['u.public_id', 'u.name']);

        return ['id' => $u?->public_id, 'name' => $u?->name];
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
