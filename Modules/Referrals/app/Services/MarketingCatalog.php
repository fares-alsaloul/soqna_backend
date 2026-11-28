<?php

namespace Modules\Referrals\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PublicCatalog;

/**
 * Products a marketer can promote (P12 task 3): active, visible, priced in the display currency, flagged
 * is_marketable by the administration, and with a commission rule in force now. Same unified price as every
 * other screen (D-80); no reseller price exists (D-02).
 */
class MarketingCatalog
{
    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly CommissionRuleResolver $resolver,
    ) {}

    /** @return Builder<Product> */
    public function products(string $currency): Builder
    {
        $now = now();

        return $this->catalog->priced($this->catalog->products($currency), $currency)
            ->where('products.is_marketable', true)
            ->whereExists(function ($q) use ($now): void {
                $q->selectRaw('1')->from('product_commission_rules as r')
                    ->whereColumn('r.product_id', 'products.id')
                    ->whereNull('r.superseded_at')
                    ->where('r.is_active', true)
                    ->where('r.created_at', '<=', $now)
                    ->where(fn ($w) => $w->whereNull('r.starts_at')->orWhere('r.starts_at', '<=', $now))
                    ->where(fn ($w) => $w->whereNull('r.ends_at')->orWhere('r.ends_at', '>', $now));
            });
    }

    /** True when a marketer may create or use a link for this product now. */
    public function isMarketable(Product $product, string $currency = 'YER'): bool
    {
        return $product->is_marketable && $this->resolver->ruleAt($product) !== null
            && $this->products($currency)->whereKey($product->id)->exists();
    }

    /**
     * The commission shown to the marketer, prominent with its currency (D-04).
     *
     * @return array{type: string, amount_per_unit: array{amount: string, currency: string}|null, rate_percent: string|null, ends_at: string|null}|null
     */
    public function commission(Product $product, string $currency): ?array
    {
        $quote = $this->resolver->activeFor($product, $currency);
        if ($quote === null) {
            return null;
        }

        return [
            'type' => $quote['type'],
            'amount_per_unit' => ['amount' => $quote['unit_amount'], 'currency' => $currency],
            'rate_percent' => $quote['rate_percent'],
            'ends_at' => $quote['ends_at'],
        ];
    }
}
