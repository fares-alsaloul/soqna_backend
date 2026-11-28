<?php

namespace Modules\Payouts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;
use Modules\Payouts\Enums\PayoutRequestRequestType as RequestType;
use Modules\Payouts\Enums\PayoutRequestStatus;
use Modules\Payouts\Http\Resources\PayoutPresenter;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Payouts\Services\PayoutReviewService;
use Modules\Payouts\Services\PayoutService;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Resellers\Services\ResellerEligibility;

/**
 * The marketer's payouts (reseller.active, own only). The type is explicit: full takes the whole available
 * balance computed by the server; partial takes the amount sent (D-09). Figures in the body are ignored.
 */
class PayoutController extends Controller
{
    public function __construct(private readonly PayoutService $payouts, private readonly ResellerEligibility $eligibility) {}

    /** POST /payouts/preview: what would be paid, before confirmation (D-16, D-25). Holds nothing. */
    public function preview(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $q = $this->payouts->quote($this->profile($request), $data['currency'], $data['type'], $data['amount'], $data['account'], $data['payout_currency']);

        return ApiResponse::success([
            'request_type' => $q['type']->value,
            'gross_amount' => ['amount' => $q['gross'], 'currency' => $data['currency']],
            'payout_currency' => $q['payout_currency'],
            'exchange_rate' => $q['rate'],
            'converted_amount' => ['amount' => $q['converted'], 'currency' => $q['payout_currency']],
            'conversion_fee' => ['amount' => $q['conversion_fee'], 'currency' => $q['payout_currency']],
            'payout_fee' => ['amount' => $q['payout_fee'], 'currency' => $q['payout_currency']],
            'net_amount' => ['amount' => $q['net'], 'currency' => $q['payout_currency']],
            'min_amount' => $q['min_amount'] === null ? null : ['amount' => $q['min_amount'], 'currency' => $q['payout_currency']],
        ]);
    }

    /** POST /payouts with Idempotency-Key: steps 1 to 3 (recompute, check, hold). */
    public function store(Request $request): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 16 || strlen($key) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['Idempotency-Key' => [__('orders.idempotency_key_required')]]);
        }
        $data = $this->validated($request);
        /** @var User $user */
        $user = $request->user();

        $payout = $this->payouts->request($this->profile($request), $user, $data['currency'], $data['type'], $data['amount'], $data['account'], $data['payout_currency'], $key);

        return ApiResponse::success(PayoutPresenter::present($payout), status: $payout->wasRecentlyCreated ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(PayoutRequestStatus::class)],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);
        $page = PayoutRequest::query()->where('reseller_profile_id', $this->profile($request)->id)
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (PayoutRequest $p) => PayoutPresenter::present($p)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function show(Request $request, string $payoutId): JsonResponse
    {
        $payout = PayoutRequest::query()->where('public_id', $payoutId)->where('reseller_profile_id', $this->profile($request)->id)->firstOrFail();

        return ApiResponse::success(PayoutPresenter::present($payout, withItems: true));
    }

    /** POST /payouts/{payoutId}/cancel: before the review only (D-122); the held amount is available again. */
    public function cancel(Request $request, string $payoutId, PayoutReviewService $review): JsonResponse
    {
        $payout = PayoutRequest::query()->where('public_id', $payoutId)->where('reseller_profile_id', $this->profile($request)->id)->firstOrFail();
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success(PayoutPresenter::present($review->cancelByReseller($payout, $user)));
    }

    /** @return array{currency: string, type: RequestType, amount: ?string, account: int, payout_currency: string} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'request_type' => ['required', Rule::enum(RequestType::class)],
            'amount' => [Rule::requiredIf($request->input('request_type') === 'partial'), 'nullable', 'string'],
            'payout_account_id' => ['required', 'integer'],
            'payout_currency' => ['sometimes', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
        ]);
        $currency = strtoupper((string) $data['currency']);
        $type = RequestType::from((string) $data['request_type']);

        return [
            'currency' => $currency,
            'type' => $type,
            'amount' => $type === RequestType::Partial ? (string) $data['amount'] : null, // full: the server decides
            'account' => (int) $data['payout_account_id'],
            'payout_currency' => strtoupper((string) ($data['payout_currency'] ?? $currency)),
        ];
    }

    private function profile(Request $request): ResellerProfile
    {
        /** @var User $user */
        $user = $request->user();

        return $this->eligibility->activeProfile($user) ?? abort(403);
    }
}
