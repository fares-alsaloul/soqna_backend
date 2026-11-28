<?php

namespace Modules\Payouts\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Payouts\Enums\PayoutFeeRuleFeeType as FeeType;
use Modules\Payouts\Enums\PayoutFeeRuleMethodType as Method;
use Modules\Payouts\Models\CurrencyConversionFeeRule;
use Modules\Payouts\Models\PayoutFeeRule;
use Modules\Payouts\Services\PayoutFeeService;

/** Payout and conversion fee rules (payout_fees.manage: finance). Append-only history; the rule in force is flagged. */
class FeeRuleController extends Controller
{
    public function __construct(private readonly PayoutFeeService $fees) {}

    public function payoutIndex(): JsonResponse
    {
        $rules = PayoutFeeRule::query()->orderBy('method_type')->orderBy('currency')->orderByDesc('starts_at')->orderByDesc('id')->get();

        return ApiResponse::success($rules->map(fn (PayoutFeeRule $r) => [
            'id' => $r->id, 'method_type' => $r->method_type->value, 'currency' => $r->currency,
            'fee_type' => $r->fee_type->value, 'fee_value' => (string) $r->fee_value,
            'min_amount' => $r->min_amount === null ? null : (string) $r->min_amount,
            'starts_at' => $r->starts_at->toIso8601String(),
            'in_force' => $this->fees->payoutRule($r->method_type, $r->currency)?->id === $r->id,
        ])->values()->all());
    }

    public function payoutStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'method_type' => ['required', Rule::enum(Method::class)],
            'currency' => ['required', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
            'fee_type' => ['required', Rule::enum(FeeType::class)],
            'fee_value' => ['required', 'string'],
            'min_amount' => ['sometimes', 'nullable', 'string'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $rule = $this->fees->addPayoutRule(Method::from((string) $data['method_type']), strtoupper((string) $data['currency']), FeeType::from((string) $data['fee_type']),
            (string) $data['fee_value'], isset($data['min_amount']) ? (string) $data['min_amount'] : null,
            isset($data['starts_at']) ? Carbon::parse((string) $data['starts_at']) : null, $this->staff($request));

        return ApiResponse::success(['id' => $rule->id, 'starts_at' => $rule->starts_at->toIso8601String()], status: 201);
    }

    public function conversionIndex(): JsonResponse
    {
        $rules = CurrencyConversionFeeRule::query()->orderBy('from_currency')->orderBy('to_currency')->orderByDesc('starts_at')->orderByDesc('id')->get();

        return ApiResponse::success($rules->map(fn (CurrencyConversionFeeRule $r) => [
            'id' => $r->id, 'from_currency' => $r->from_currency, 'to_currency' => $r->to_currency,
            'fee_type' => $r->fee_type->value, 'fee_value' => (string) $r->fee_value,
            'starts_at' => $r->starts_at->toIso8601String(),
            'in_force' => $this->fees->conversionRule($r->from_currency, $r->to_currency)?->id === $r->id,
        ])->values()->all());
    }

    public function conversionStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_currency' => ['required', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
            'to_currency' => ['required', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
            'fee_type' => ['required', Rule::enum(FeeType::class)],
            'fee_value' => ['required', 'string'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $rule = $this->fees->addConversionRule(strtoupper((string) $data['from_currency']), strtoupper((string) $data['to_currency']),
            FeeType::from((string) $data['fee_type']), (string) $data['fee_value'],
            isset($data['starts_at']) ? Carbon::parse((string) $data['starts_at']) : null, $this->staff($request));

        return ApiResponse::success(['id' => $rule->id, 'starts_at' => $rule->starts_at->toIso8601String()], status: 201);
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
