<?php

namespace Modules\Referrals\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Models\Product;
use Modules\Currency\Models\Currency;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Models\ProductCommissionRule;

/**
 * Admin management of per-product commission rules (P12, commission_rules.manage).
 *
 * - Exactly one type per rule: fixed (YER base amount, optional manual SAR/USD) or percentage (D-89, D-90).
 * - Editing creates a new version and supersedes the current one in the same transaction, so history is never
 *   changed and two versions are never in force together.
 * - Pause / resume act on the current version (D-55: no commission for orders created while paused).
 * - D-60 (fixed only, D-98): a fixed rule cannot be active unless every active non-YER currency has a manual
 *   amount or an exchange rate in force.
 */
class CommissionRuleService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ExchangeRateService $rates,
    ) {}

    /**
     * @param  array<string, string>  $manualAmounts  currency => amount (SAR, USD; fixed only)
     */
    public function createVersion(
        Product $product,
        Type $type,
        ?string $baseAmountYer,
        ?string $ratePercent,
        array $manualAmounts,
        ?DateTimeInterface $startsAt,
        ?DateTimeInterface $endsAt,
        User $actor,
    ): ProductCommissionRule {
        $this->validate($type, $baseAmountYer, $ratePercent, $manualAmounts, $startsAt, $endsAt);
        if ($type === Type::Fixed) {
            $this->assertConvertible($manualAmounts);
        }

        [$rule, $previous] = DB::transaction(function () use ($product, $type, $baseAmountYer, $ratePercent, $manualAmounts, $startsAt, $endsAt, $actor): array {
            // Serialise versions per product.
            Product::query()->whereKey($product->id)->lockForUpdate()->first();

            $previous = $this->current($product);
            $previous?->forceFill(['superseded_at' => now()])->save();

            $rule = new ProductCommissionRule;
            $rule->forceFill([
                'product_id' => $product->id,
                'version' => (int) ProductCommissionRule::query()->where('product_id', $product->id)->max('version') + 1,
                'commission_type' => $type,
                'base_amount_yer' => $type === Type::Fixed ? $baseAmountYer : null,
                'rate_percent' => $type === Type::Percentage ? $ratePercent : null,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'is_active' => true,
                'created_by' => $actor->id,
            ])->save();

            if ($type === Type::Fixed) {
                foreach ($manualAmounts as $currency => $amount) {
                    DB::table('product_commission_rule_amounts')->insert([
                        'rule_id' => $rule->id, 'currency' => $currency, 'amount' => $amount, 'created_at' => now(),
                    ]);
                }
            }

            return [$rule, $previous];
        });

        $this->audit->record('commission_rules.version_created', $product, before: $previous === null ? [] : $this->snapshot($previous), after: $this->snapshot($rule), actor: $actor);

        return $rule;
    }

    public function pause(ProductCommissionRule $rule, User $actor): ProductCommissionRule
    {
        return $this->setActive($rule, false, $actor);
    }

    public function resume(ProductCommissionRule $rule, User $actor): ProductCommissionRule
    {
        if ($rule->commission_type === Type::Fixed) {
            $this->assertConvertible($this->manualAmounts($rule));
        }

        return $this->setActive($rule, true, $actor);
    }

    /** The current (not superseded) version of the product's rule, active or paused. */
    public function current(Product $product): ?ProductCommissionRule
    {
        return ProductCommissionRule::query()->where('product_id', $product->id)->whereNull('superseded_at')->latest('version')->first();
    }

    /** @return array<string, string> currency => amount */
    public function manualAmounts(ProductCommissionRule $rule): array
    {
        /** @var array<string, string> $amounts */
        $amounts = DB::table('product_commission_rule_amounts')->where('rule_id', $rule->id)->pluck('amount', 'currency')->all();

        return $amounts;
    }

    /**
     * Server-side preview for the admin form: what a fixed rule pays in each active currency right now.
     *
     * @param  array<string, string>  $manualAmounts
     * @return list<array{currency: string, amount: string|null, source: string, exchange_rate: string|null}>
     */
    public function previewFixed(string $baseAmountYer, array $manualAmounts): array
    {
        $rows = [];
        foreach ($this->activeCurrencies() as $currency) {
            if ($currency === 'YER') {
                $rows[] = ['currency' => 'YER', 'amount' => ExchangeRateService::round($baseAmountYer, 0), 'source' => 'base', 'exchange_rate' => null];
            } elseif (isset($manualAmounts[$currency])) {
                $rows[] = ['currency' => $currency, 'amount' => $manualAmounts[$currency], 'source' => 'manual', 'exchange_rate' => null];
            } else {
                $converted = $this->rates->convert($baseAmountYer, 'YER', $currency);
                $rows[] = [
                    'currency' => $currency,
                    'amount' => $converted['amount'] ?? null,
                    'source' => $converted === null ? 'unavailable' : 'converted',
                    'exchange_rate' => $converted['rate'] ?? null,
                ];
            }
        }

        return $rows;
    }

    // ---------------------------------------------------------------------------------

    private function setActive(ProductCommissionRule $rule, bool $active, User $actor): ProductCommissionRule
    {
        $rule = DB::transaction(function () use ($rule, $active): ProductCommissionRule {
            $rule = ProductCommissionRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
            if ($rule->superseded_at !== null) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'referrals.rule_superseded');
            }
            if ($rule->is_active === $active) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, $active ? 'referrals.rule_already_active' : 'referrals.rule_already_paused');
            }
            $rule->forceFill(['is_active' => $active])->save();

            return $rule;
        });

        $this->audit->record($active ? 'commission_rules.resumed' : 'commission_rules.paused', $rule, before: ['is_active' => ! $active], after: ['is_active' => $active], actor: $actor);

        return $rule;
    }

    /** @param  array<string, string>  $manualAmounts */
    private function validate(Type $type, ?string $base, ?string $rate, array $manualAmounts, ?DateTimeInterface $startsAt, ?DateTimeInterface $endsAt): void
    {
        $errors = [];
        $invalidType = false;

        if ($type === Type::Fixed) {
            if ($base === null || ! preg_match('/^\d{1,16}$/', $base) || bccomp($base, '0') <= 0) {
                $errors['base_amount_yer'] = [__('referrals.base_amount_invalid')];
            }
            if ($rate !== null) {
                $invalidType = true;
                $errors['rate_percent'] = [__('referrals.one_type_only')];
            }
            foreach ($manualAmounts as $currency => $amount) {
                $decimals = Currency::query()->where('code', $currency)->where('is_active', true)->value('decimal_places');
                if ($currency === 'YER' || $decimals === null) {
                    $errors["manual_amounts.{$currency}"] = [__('referrals.manual_currency_invalid')];
                } elseif (! preg_match('/^\d{1,16}(\.\d{1,'.max(1, (int) $decimals).'})?$/', $amount) || bccomp($amount, '0', 4) <= 0) {
                    $errors["manual_amounts.{$currency}"] = [__('referrals.amount_invalid', ['decimals' => (int) $decimals])];
                }
            }
        } else {
            // D-99: 0.01% to 100% with two decimals.
            if ($rate === null || ! preg_match('/^\d{1,3}(\.\d{1,2})?$/', $rate) || bccomp($rate, '0.01', 2) < 0 || bccomp($rate, '100', 2) > 0) {
                $errors['rate_percent'] = [__('referrals.rate_invalid')];
            }
            if ($base !== null || $manualAmounts !== []) {
                $invalidType = true;
                $errors['base_amount_yer'] = [__('referrals.one_type_only')];
            }
        }

        if ($startsAt !== null && $endsAt !== null && CarbonImmutable::instance($endsAt)->lessThanOrEqualTo(CarbonImmutable::instance($startsAt))) {
            $errors['ends_at'] = [__('referrals.period_invalid')];
        }
        if ($endsAt !== null && CarbonImmutable::instance($endsAt)->isPast()) {
            $errors['ends_at'] = [__('referrals.period_invalid')];
        }

        if ($errors !== []) {
            // D-89: both types at once is COMMISSION_RULE_INVALID_TYPE (error-codes.md §5); other problems are field errors.
            throw $invalidType
                ? new ApiException('COMMISSION_RULE_INVALID_TYPE', 422, 'referrals.commission_rule_invalid_type', errors: $errors)
                : new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: $errors);
        }
    }

    /**
     * D-60: every active currency other than YER needs a manual amount or a rate in force.
     *
     * @param  array<string, string>  $manualAmounts
     */
    private function assertConvertible(array $manualAmounts): void
    {
        $missing = [];
        foreach ($this->activeCurrencies() as $currency) {
            if ($currency !== 'YER' && ! isset($manualAmounts[$currency]) && $this->rates->rateAt('YER', $currency) === null) {
                $missing[] = $currency;
            }
        }

        if ($missing !== []) {
            throw new ApiException('COMMISSION_RULE_MISSING_CURRENCY_AMOUNT', 422, 'referrals.commission_rule_missing_amount', errors: [
                'manual_amounts' => [__('referrals.currency_not_covered', ['currencies' => implode(', ', $missing)])],
            ]);
        }
    }

    /** @return list<string> */
    private function activeCurrencies(): array
    {
        /** @var list<string> $codes */
        $codes = Currency::query()->where('is_active', true)->orderBy('code')->pluck('code')->all();

        return $codes;
    }

    /** @return array<string, mixed> */
    private function snapshot(ProductCommissionRule $rule): array
    {
        return [
            'rule_id' => $rule->id,
            'version' => $rule->version,
            'type' => $rule->commission_type->value,
            'base_amount_yer' => $rule->base_amount_yer,
            'rate_percent' => $rule->rate_percent,
            'manual_amounts' => $this->manualAmounts($rule),
            'starts_at' => $rule->starts_at?->toIso8601String(),
            'ends_at' => $rule->ends_at?->toIso8601String(),
            'is_active' => $rule->is_active,
        ];
    }
}
