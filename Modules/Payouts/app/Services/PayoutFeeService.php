<?php

namespace Modules\Payouts\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Currency\Models\Currency;
use Modules\Payouts\Enums\PayoutFeeRuleFeeType as FeeType;
use Modules\Payouts\Enums\PayoutFeeRuleMethodType as Method;
use Modules\Payouts\Models\CurrencyConversionFeeRule;
use Modules\Payouts\Models\PayoutFeeRule;

/**
 * Payout fees and minimums per method and currency, and conversion fees per currency pair (D-25, D-26, D-66).
 *
 * - Fixed or percentage, deducted from the amount withdrawn. Values come from the panel only (D-96).
 * - Append-only versions with a start time, so a change never alters an earlier request; a future start waits.
 * - A method supports a currency while it has a rule in force for it (D-121). No rule, no payout (D-120).
 */
class PayoutFeeService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function payoutRule(Method $method, string $currency, ?DateTimeInterface $at = null): ?PayoutFeeRule
    {
        return PayoutFeeRule::query()->where('method_type', $method->value)->where('currency', $currency)
            ->where('starts_at', '<=', $at ?? now())->orderByDesc('starts_at')->orderByDesc('id')->first();
    }

    public function conversionRule(string $from, string $to, ?DateTimeInterface $at = null): ?CurrencyConversionFeeRule
    {
        return CurrencyConversionFeeRule::query()->where('from_currency', $from)->where('to_currency', $to)
            ->where('starts_at', '<=', $at ?? now())->orderByDesc('starts_at')->orderByDesc('id')->first();
    }

    /** Fee on an amount: a fixed value, or a percentage rounded half-up to the currency's decimals. */
    public function fee(FeeType|string $type, string $value, string $amount, int $decimals): string
    {
        $type = $type instanceof FeeType ? $type->value : $type;
        if ($type === FeeType::Fixed->value) {
            return bcadd($value, '0', $decimals);
        }
        $raw = bcdiv(bcmul($amount, $value, 8), '100', 8);
        $half = '0.'.str_repeat('0', $decimals).'5';

        return bcadd(bcadd($raw, $half, 8), '0', $decimals); // half-up for positive amounts
    }

    public function addPayoutRule(Method $method, string $currency, FeeType $type, string $value, ?string $minAmount, ?Carbon $startsAt, User $actor): PayoutFeeRule
    {
        $decimals = $this->decimals($currency);
        $this->assertValue($type, $value, $decimals);
        if ($minAmount !== null && ! $this->fits($minAmount, $decimals)) {
            $this->invalid('min_amount', __('payouts.amount_decimals', ['decimals' => $decimals]));
        }

        $rule = new PayoutFeeRule;
        $rule->forceFill([
            'method_type' => $method, 'currency' => $currency, 'fee_type' => $type, 'fee_value' => $value,
            'min_amount' => $minAmount, 'starts_at' => $this->start($startsAt), 'created_by' => $actor->id, 'created_at' => now(),
        ]);
        $this->save($rule);
        $this->audit->record('payout_fee_rules.created', $rule, after: $rule->only(['method_type', 'currency', 'fee_type', 'fee_value', 'min_amount', 'starts_at']), actor: $actor);

        return $rule;
    }

    public function addConversionRule(string $from, string $to, FeeType $type, string $value, ?Carbon $startsAt, User $actor): CurrencyConversionFeeRule
    {
        if ($from === $to) {
            $this->invalid('to_currency', __('payouts.same_currency'));
        }
        $this->assertValue($type, $value, $this->decimals($to)); // the fee is taken from the converted amount

        $rule = new CurrencyConversionFeeRule;
        $rule->forceFill([
            'from_currency' => $from, 'to_currency' => $to, 'fee_type' => $type->value, 'fee_value' => $value,
            'starts_at' => $this->start($startsAt), 'created_by' => $actor->id, 'created_at' => now(),
        ]);
        $this->save($rule);
        $this->audit->record('conversion_fee_rules.created', $rule, after: $rule->only(['from_currency', 'to_currency', 'fee_type', 'fee_value', 'starts_at']), actor: $actor);

        return $rule;
    }

    public function decimals(string $currency): int
    {
        return (int) (Currency::query()->whereKey($currency)->value('decimal_places') ?? 2);
    }

    private function assertValue(FeeType $type, string $value, int $decimals): void
    {
        $ok = $type === FeeType::Percentage
            ? preg_match('/^\d{1,3}(\.\d{1,2})?$/', $value) === 1 && bccomp($value, '100', 2) <= 0
            : $this->fits($value, $decimals);
        if (! $ok) {
            $this->invalid('fee_value', $type === FeeType::Percentage ? __('payouts.percentage_range') : __('payouts.amount_decimals', ['decimals' => $decimals]));
        }
    }

    private function fits(string $amount, int $decimals): bool
    {
        return preg_match($decimals > 0 ? '/^\d{1,16}(\.\d{1,'.$decimals.'})?$/' : '/^\d{1,16}$/', $amount) === 1;
    }

    private function start(?Carbon $startsAt): Carbon
    {
        if ($startsAt !== null && $startsAt->isPast() && $startsAt->diffInSeconds(now()) > 60) {
            $this->invalid('starts_at', __('payouts.start_in_past'));
        }

        return $startsAt ?? now();
    }

    private function save(PayoutFeeRule|CurrencyConversionFeeRule $rule): void
    {
        try {
            $rule->save();
        } catch (UniqueConstraintViolationException) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'payouts.rule_start_taken');
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [$field => [$message]]);
    }
}
