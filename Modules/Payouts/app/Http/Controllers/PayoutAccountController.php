<?php

namespace Modules\Payouts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Payouts\Enums\ResellerPayoutAccountMethodType as Method;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Payouts\Services\PayoutAccountService;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Resellers\Services\ResellerEligibility;

/** The marketer's payout accounts (reseller.active, own only; another marketer's account is 404). */
class PayoutAccountController extends Controller
{
    public function __construct(private readonly PayoutAccountService $accounts, private readonly ResellerEligibility $eligibility) {}

    public function index(Request $request): JsonResponse
    {
        $list = ResellerPayoutAccount::query()->where('reseller_profile_id', $this->profile($request)->id)->where('is_active', true)->orderByDesc('is_default')->orderBy('id')->get();

        return ApiResponse::success($list->map(fn (ResellerPayoutAccount $a) => PayoutAccountService::present($a))->values()->all());
    }

    /** POST /payout-accounts/request-otp: a code to the marketer's own phone (D-25). */
    public function requestOtp(Request $request): JsonResponse
    {
        $this->profile($request);
        $this->accounts->requestOtp($this->user($request), app()->getLocale());

        return ApiResponse::success(['sent' => true]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'method_type' => ['required', Rule::enum(Method::class)],
            'method_name' => ['required', 'string', 'max:100'],
            ...$this->detailRules(required: true),
            'is_default' => ['sometimes', 'boolean'],
            'otp_code' => ['required', 'string', 'max:10'],
        ]);

        $account = $this->accounts->add($this->profile($request), $this->user($request), Method::from((string) $data['method_type']),
            trim((string) $data['method_name']), $this->details($data['details']), (bool) ($data['is_default'] ?? false), (string) $data['otp_code']);

        return ApiResponse::success(PayoutAccountService::present($account), status: 201);
    }

    public function update(Request $request, int $accountId): JsonResponse
    {
        $account = ResellerPayoutAccount::query()->where('reseller_profile_id', $this->profile($request)->id)->findOrFail($accountId);
        $data = $request->validate([
            'method_name' => ['sometimes', 'string', 'max:100'],
            ...$this->detailRules(required: false),
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'otp_code' => ['required', 'string', 'max:10'],
        ]);

        $changes = array_filter([
            'method_name' => isset($data['method_name']) ? trim((string) $data['method_name']) : null,
            'details' => isset($data['details']) ? $this->details($data['details']) : null,
            'is_default' => isset($data['is_default']) ? (bool) $data['is_default'] : null,
            'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : null,
        ], fn ($v) => $v !== null);
        $account = $this->accounts->change($account, $this->user($request), $changes, (string) $data['otp_code']);

        return ApiResponse::success(PayoutAccountService::present($account));
    }

    /** @return array<string, list<string>> */
    private function detailRules(bool $required): array
    {
        $need = $required ? 'required' : 'required_with:details';

        return [
            'details' => [$required ? 'required' : 'sometimes', 'array'],
            'details.account_name' => [$need, 'string', 'max:150'],
            'details.account_number' => [$need, 'string', 'max:64', 'regex:/^[A-Za-z0-9 +\-]+$/'],
            'details.bank_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'details.branch' => ['sometimes', 'nullable', 'string', 'max:100'],
            'details.iban' => ['sometimes', 'nullable', 'string', 'max:34', 'regex:/^[A-Za-z0-9 ]+$/'],
            'details.notes' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function details(array $input): array
    {
        $out = [];
        foreach (['account_name', 'account_number', 'bank_name', 'branch', 'iban', 'notes'] as $key) {
            if (isset($input[$key]) && trim((string) $input[$key]) !== '') {
                $out[$key] = trim((string) $input[$key]);
            }
        }

        return $out;
    }

    private function profile(Request $request): ResellerProfile
    {
        return $this->eligibility->activeProfile($this->user($request)) ?? abort(403);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
