<?php

namespace Modules\Referrals\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PricingService;
use Modules\Currency\Models\Currency;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Models\ProductCommissionRule;

/**
 * The only source of a product's commission per unit (P12). No commission is created here (P16).
 *
 * The rule in force at a moment: the version created before it and not superseded at it, active (not paused),
 * and inside its display period (starts_at / ends_at) when one is set.
 *
 * Fixed (D-03, D-05, D-27, D-98): YER uses the base amount; SAR/USD use the manual amount when set (BR-024),
 * otherwise the base amount converted at the rate in force (half-up). No rate: no commission (BR-027).
 * Percentage (D-90, D-97, D-98, D-99): (unified price − product discount 0) × rate, in the order currency directly,
 * rounded half-up per unit to the currency's precision; the order line multiplies by the quantity (D-65).
 */
class CommissionRuleResolver
{
    public function __construct(
        private readonly ExchangeRateService $rates,
        private readonly PricingService $pricing,
    ) {}

    public function ruleAt(Product $product, ?DateTimeInterface $at = null): ?ProductCommissionRule
    {
        $at = CarbonImmutable::instance($at ?? now());

        return ProductCommissionRule::query()
            ->where('product_id', $product->id)
            ->where('created_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('superseded_at')->orWhere('superseded_at', '>', $at))
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Commission per unit for the product in the order currency, or null when there is none
     * (no rule in force, paused, outside its period, no exchange rate, or no product price for a percentage).
     *
     * @return array{
     *     rule_id: int, version: int, type: string, currency: string, unit_amount: string,
     *     source: string, rate_percent: string|null, base_amount: string|null,
     *     exchange_rate: string|null, exchange_rate_id: int|null, ends_at: string|null
     * }|null
     */
    public function activeFor(Product $product, string $currency, ?DateTimeInterface $at = null): ?array
    {
        $rule = $this->ruleAt($product, $at);
        if ($rule === null) {
            return null;
        }

        $base = [
            'rule_id' => $rule->id,
            'version' => $rule->version,
            'type' => $rule->commission_type->value,
            'currency' => $currency,
            'rate_percent' => null,
            'base_amount' => null,
            'exchange_rate' => null,
            'exchange_rate_id' => null,
            'ends_at' => $rule->ends_at?->toIso8601String(),
        ];

        if ($rule->commission_type === Type::Percentage) {
            $price = $this->pricing->effectivePrice($product, $currency, $at);
            if ($price === null) {
                return null;
            }

            $discount = '0'; // D-97: no product discount in the first release.
            $amount = bcmul(bcsub((string) $price->amount, $discount, 4), bcdiv((string) $rule->rate_percent, '100', 6), 8);

            return array_merge($base, [
                'unit_amount' => ExchangeRateService::round($amount, $this->decimals($currency)),
                'source' => 'percentage',
                'rate_percent' => (string) $rule->rate_percent,
                'base_amount' => (string) $price->amount,
            ]);
        }

        if ($currency === 'YER') {
            return array_merge($base, [
                'unit_amount' => ExchangeRateService::round((string) $rule->base_amount_yer, 0),
                'source' => 'base',
                'base_amount' => (string) $rule->base_amount_yer,
            ]);
        }

        $manual = DB::table('product_commission_rule_amounts')->where('rule_id', $rule->id)->where('currency', $currency)->value('amount');
        if ($manual !== null) {
            return array_merge($base, ['unit_amount' => (string) $manual, 'source' => 'manual', 'base_amount' => (string) $rule->base_amount_yer]);
        }

        $converted = $this->rates->convert((string) $rule->base_amount_yer, 'YER', $currency, $at);
        if ($converted === null) {
            return null; // BR-027: no rate in force, never an old one.
        }

        return array_merge($base, [
            'unit_amount' => $converted['amount'],
            'source' => 'converted',
            'base_amount' => (string) $rule->base_amount_yer,
            'exchange_rate' => $converted['rate'],
            'exchange_rate_id' => $converted['rate_id'],
        ]);
    }

    private function decimals(string $currency): int
    {
        return (int) (Currency::query()->where('code', $currency)->value('decimal_places') ?? 2);
    }
}
