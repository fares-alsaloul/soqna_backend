<?php

namespace Modules\Catalog\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Currency\Models\Currency;
use Modules\Inventory\Services\StockAvailability;

/**
 * Read side of the catalog for the app and the public web (P09).
 *
 * Only active products in visible categories that have stock (D-164: a product with no available
 * units is hidden from customers and marketers, and comes back by itself when stock arrives).
 * The price follows PricingService::effectivePrice() (the YER price, converted for other currencies),
 * loaded in one sub-query so lists have no N+1. Lists only show products that have a price in the
 * display currency (BR-127).
 */
class PublicCatalog
{
    public const DEFAULT_CURRENCY = 'YER';

    /**
     * Display currency: ?currency=, then the signed-in user's preference, then YER (D-28).
     * A preference for a currency deactivated later falls back to YER (D-155); an explicit inactive ?currency= is 422.
     */
    public function currency(Request $request): Currency
    {
        $code = $request->query('currency');
        if (! is_string($code) || $code === '') {
            $user = $request->user('sanctum');
            $code = $user instanceof User ? $user->preferred_currency : self::DEFAULT_CURRENCY;
            if (! Currency::query()->where('code', strtoupper((string) $code))->where('is_active', true)->exists()) {
                $code = self::DEFAULT_CURRENCY;
            }
        }

        $currency = Currency::query()->where('code', strtoupper($code))->where('is_active', true)->first();
        if ($currency === null) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'currency' => [__('catalog.currency_not_active')],
            ]);
        }

        return $currency;
    }

    /**
     * Active categories whose ancestors are all active, in display order.
     *
     * @return Collection<int, Category>
     */
    public function visibleCategories(): Collection
    {
        // Cached on the current request, not on this object: controllers (and this service) can
        // outlive a request, and a stale list would show disabled categories.
        $attributes = request()->attributes;
        $cached = $attributes->get('catalog.visible_categories');
        if ($cached instanceof Collection) {
            return $cached;
        }

        $visible = $this->loadVisibleCategories();
        $attributes->set('catalog.visible_categories', $visible);

        return $visible;
    }

    /** @return Collection<int, Category> */
    private function loadVisibleCategories(): Collection
    {
        $all = Category::query()->with('categoryTranslations')->orderBy('sort_order')->orderBy('id')->get();
        $byId = $all->keyBy('id');

        return $all->filter(function (Category $category) use ($byId): bool {
            $seen = [];
            for ($c = $category; $c !== null; $c = $c->parent_id === null ? null : $byId->get($c->parent_id)) {
                if (! $c->is_active || isset($seen[$c->id])) {
                    return false;
                }
                $seen[$c->id] = true;
            }

            return true;
        })->values();
    }

    /** @return list<int> the category and every visible descendant */
    public function categoryWithDescendants(int $categoryId): array
    {
        $visible = $this->visibleCategories();
        $ids = [$categoryId];

        for ($i = 0; $i < count($ids); $i++) {
            foreach ($visible->where('parent_id', $ids[$i]) as $child) {
                $ids[] = (int) $child->getKey();
            }
        }

        return $visible->contains('id', $categoryId) ? $ids : [];
    }

    /**
     * Active products in visible categories, with the price column `current_price` for the currency.
     *
     * @return Builder<Product>
     */
    public function products(string $currency): Builder
    {
        return Product::query()
            ->select('products.*')
            ->selectSub($this->priceSubQuery($currency), 'current_price')
            ->selectSub($this->regularPriceSubQuery($currency), 'regular_price')
            ->selectSub(app(StockAvailability::class)->subQuery(), 'available_units')
            // Visible reviews (D-51, D-133), in the same query: no extra query per product.
            ->selectSub(fn (QueryBuilder $q) => $q->from('product_reviews')->selectRaw('AVG(rating)')
                ->whereColumn('product_reviews.product_id', 'products.id')->where('product_reviews.status', 'visible'), 'rating_average')
            ->selectSub(fn (QueryBuilder $q) => $q->from('product_reviews')->selectRaw('COUNT(*)')
                ->whereColumn('product_reviews.product_id', 'products.id')->where('product_reviews.status', 'visible'), 'rating_count')
            ->where('status', ProductStatus::Active)
            ->where(app(StockAvailability::class)->subQuery(), '>', 0)
            ->whereIn('category_id', $this->visibleCategories()->pluck('id'))
            ->with($this->relations());
    }

    /**
     * Only products with a price in the currency (they are the ones that can be sold in it).
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function priced(Builder $query, string $currency): Builder
    {
        return $query->where($this->priceSubQuery($currency), '>', 0);
    }

    /** @return array<int|string, \Closure|string> */
    public function relations(): array
    {
        $locales = array_values(array_unique([app()->getLocale(), 'ar']));

        return [
            'productTranslations' => fn ($q) => $q->whereIn('locale', $locales),
            'primaryImage',
        ];
    }

    /**
     * Sub-query for the amount paid (same rule as PricingService::effectivePrice()): the YER price,
     * lowered by a discount in force (D-165), converted for other currencies (D-164).
     *
     * @return \Closure(QueryBuilder): void
     */
    public function priceSubQuery(string $currency): \Closure
    {
        return $this->amountSubQuery($currency, true);
    }

    /**
     * Sub-query for the regular amount before any discount (PricingService::regularPrice()),
     * shown struck through while a discount runs (D-165).
     *
     * @return \Closure(QueryBuilder): void
     */
    public function regularPriceSubQuery(string $currency): \Closure
    {
        return $this->amountSubQuery($currency, false);
    }

    /** @return \Closure(QueryBuilder): void */
    private function amountSubQuery(string $currency, bool $withDiscount): \Closure
    {
        $now = now();
        $base = PricingService::BASE_CURRENCY;

        $regular = '(SELECT pp.amount FROM product_prices pp WHERE pp.product_id = products.id AND pp.currency = ? AND pp.starts_at <= ? ORDER BY pp.starts_at DESC LIMIT 1)';
        $regularBindings = [$base, $now];
        $yer = $regular;
        $bindings = $regularBindings;
        if ($withDiscount) {
            // A discount only lowers the price: LEAST() ignores one at or above the regular price.
            $sale = '(SELECT d.sale_amount_yer FROM product_discounts d WHERE d.product_id = products.id AND d.starts_at <= ?'
                .' AND (d.ends_at IS NULL OR d.ends_at > ?) AND (d.stopped_at IS NULL OR d.stopped_at > ?)'
                .' ORDER BY d.starts_at DESC, d.id DESC LIMIT 1)';
            $yer = "LEAST({$regular}, COALESCE({$sale}, {$regular}))";
            $bindings = [...$regularBindings, $now, $now, $now, ...$regularBindings];
        }

        if ($currency === $base) {
            return fn (QueryBuilder $q) => $q->selectRaw($yer, $bindings);
        }

        // D-164: × the YER→currency rate in force, rounded half-up (MySQL ROUND on DECIMAL),
        // NULL without a rate or when it rounds to zero.
        $decimals = (int) config('souqna.catalog.converted_price_decimals', 0);
        $rate = '(SELECT er.rate FROM exchange_rates er WHERE er.from_currency = ? AND er.to_currency = ? AND er.valid_from <= ? AND er.expires_at > ? ORDER BY er.valid_from DESC, er.id DESC LIMIT 1)';

        return fn (QueryBuilder $q) => $q->selectRaw(
            "NULLIF(ROUND({$yer} * {$rate}, {$decimals}), 0)",
            [...$bindings, $base, $currency, $now, $now],
        );
    }
}
