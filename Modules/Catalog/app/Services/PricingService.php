<?php

namespace Modules\Catalog\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductDiscount;
use Modules\Catalog\Models\ProductPrice;
use Modules\Catalog\Support\ProductCacheVersion;
use Modules\Currency\Models\Currency;
use Modules\Currency\Services\ExchangeRateService;

/**
 * The only source of a product's effective price (P09).
 *
 * One unified price per product for everyone (D-80, D-81). The price is entered in YER only (D-164,
 * which replaces "entered by hand per currency" in D-28). Any other currency is computed: the YER
 * price × the YER→currency exchange rate in force (D-163), rounded half-up to
 * souqna.catalog.converted_price_decimals. So it follows the exchange rate. PublicCatalog::priceSubQuery()
 * applies the same rule in SQL. The YER history in product_prices is append-only: a price runs
 * from its starts_at until the next one starts. A product without a price in a currency (no YER
 * price, or no exchange rate in force) is not sold in it (BR-127).
 */
class PricingService
{
    public const BASE_CURRENCY = 'YER';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ExchangeRateService $rates,
    ) {}

    /**
     * The price paid for the product in the currency at the given moment (now by default), or null:
     * the discounted price while a discount is in force (D-165), otherwise the regular price.
     * Anything other than the saved YER row is computed and not saved (it has no id).
     */
    public function effectivePrice(Product $product, string $currency, ?DateTimeInterface $at = null): ?ProductPrice
    {
        return $this->priceAt($product, $currency, $at, true);
    }

    /** The regular price, before any discount (the one shown struck through while a discount runs). */
    public function regularPrice(Product $product, string $currency, ?DateTimeInterface $at = null): ?ProductPrice
    {
        return $this->priceAt($product, $currency, $at, false);
    }

    /** The discount in force at the moment (D-165), whether or not it is below the regular price. */
    public function discountAt(Product $product, ?DateTimeInterface $at = null): ?ProductDiscount
    {
        $at = CarbonImmutable::instance($at ?? now());

        return ProductDiscount::query()
            ->where('product_id', $product->id)
            ->where('starts_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))
            ->where(fn ($q) => $q->whereNull('stopped_at')->orWhere('stopped_at', '>', $at))
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }

    private function priceAt(Product $product, string $currency, ?DateTimeInterface $at, bool $withDiscount): ?ProductPrice
    {
        $at = CarbonImmutable::instance($at ?? now());
        $base = ProductPrice::query()
            ->where('product_id', $product->id)
            ->where('currency', self::BASE_CURRENCY)
            ->where('starts_at', '<=', $at)
            ->orderByDesc('starts_at')
            ->first();
        if ($base === null) {
            return null;
        }

        $yer = (string) $base->amount;
        $startsAt = $base->starts_at;
        $discount = $withDiscount ? $this->discountAt($product, $at) : null;
        // A discount only lowers the price: one at or above the regular price is ignored.
        if ($discount !== null && bccomp((string) $discount->sale_amount_yer, $yer, 2) < 0) {
            $yer = (string) $discount->sale_amount_yer;
            $startsAt = $discount->starts_at->greaterThan($startsAt) ? $discount->starts_at : $startsAt;
        } elseif ($currency === self::BASE_CURRENCY) {
            return $base;
        }

        if ($currency === self::BASE_CURRENCY) {
            return $this->computed($product, $currency, bcadd($yer, '0', 2), $startsAt);
        }

        $rate = $this->rates->rateAt(self::BASE_CURRENCY, $currency, $at);
        if ($rate === null) {
            return null;
        }

        $amount = self::convert($yer, (string) $rate->rate, $this->decimals($currency));
        if ($amount === null) {
            return null;
        }

        return $this->computed($product, $currency, $amount, $startsAt->greaterThan($rate->valid_from) ? $startsAt : $rate->valid_from);
    }

    private function computed(Product $product, string $currency, string $amount, DateTimeInterface $startsAt): ProductPrice
    {
        $price = new ProductPrice;
        $price->forceFill([
            'product_id' => $product->id,
            'currency' => $currency,
            'amount' => $amount,
            'starts_at' => $startsAt,
        ]);

        return $price;
    }

    /**
     * Whole-number percentage off for display, from the two prices the customer sees (half-up, at least 1),
     * or null when there is no reduction.
     */
    public static function discountPercent(?string $regular, ?string $paid): ?int
    {
        if ($regular === null || $paid === null || bccomp($paid, $regular, 2) >= 0 || bccomp($regular, '0', 2) <= 0) {
            return null;
        }
        $percent = ExchangeRateService::round(bcdiv(bcmul(bcsub($regular, $paid, 2), '100', 6), $regular, 6), 0);

        return max(1, (int) $percent);
    }

    /**
     * YER amount × rate, rounded half-up to the configured decimals, written with the currency's decimals.
     * Null when it rounds to zero (it could not be sold at that price).
     */
    public static function convert(string $yerAmount, string $rate, int $currencyDecimals): ?string
    {
        $rounded = ExchangeRateService::round(bcmul($yerAmount, $rate, 16), (int) config('souqna.catalog.converted_price_decimals', 0));

        return bccomp($rounded, '0', 16) > 0 ? bcadd($rounded, '0', $currencyDecimals) : null;
    }

    /** Like effectivePrice(), but throws PRICE_NOT_AVAILABLE (422) when there is none. */
    public function requirePrice(Product $product, string $currency, ?DateTimeInterface $at = null): ProductPrice
    {
        return $this->effectivePrice($product, $currency, $at)
            ?? throw new ApiException('PRICE_NOT_AVAILABLE', 422, 'catalog.price_not_available');
    }

    /**
     * Adds a new price. It starts now or at a future moment (a scheduled price); the past is never rewritten.
     * Existing rows are never updated or deleted.
     */
    public function setPrice(Product $product, string $currency, string $amount, ?DateTimeInterface $startsAt = null): ProductPrice
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $startsAt = $startsAt === null ? $now : CarbonImmutable::instance($startsAt)->startOfSecond();

        if ($startsAt->lessThan($now)) {
            throw $this->invalid('starts_at', __('catalog.price_start_in_past'));
        }

        if ($currency !== self::BASE_CURRENCY) {
            // D-164: other currencies are computed from the exchange rate, never entered.
            throw $this->invalid('currency', __('catalog.price_yer_only'));
        }

        $currencyRecord = Currency::query()->where('code', $currency)->where('is_active', true)->first();
        if ($currencyRecord === null) {
            throw $this->invalid('currency', __('catalog.currency_not_active'));
        }

        $this->assertAmount($amount, (int) $currencyRecord->decimal_places);

        $price = DB::transaction(function () use ($product, $currency, $amount, $startsAt): array {
            // Serialise price changes per product so two admins cannot add the same start.
            Product::query()->whereKey($product->id)->lockForUpdate()->first();

            $before = $this->regularPrice($product, $currency, $startsAt);

            if (ProductPrice::query()->where('product_id', $product->id)->where('currency', $currency)->where('starts_at', $startsAt)->exists()) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'catalog.price_period_conflict');
            }

            $price = new ProductPrice;
            $price->forceFill([
                'product_id' => $product->id,
                'currency' => $currency,
                'amount' => $amount,
                'starts_at' => $startsAt,
                'created_by' => auth()->id(),
            ])->save();

            return [$before, $price];
        });

        [$before, $created] = $price;

        ProductCacheVersion::bump($product->id);
        $this->audit->record('products.price.created', $product, before: [
            'currency' => $currency,
            'amount' => $before?->amount,
            'starts_at' => $before?->starts_at?->toIso8601String(),
        ], after: [
            'currency' => $currency,
            'amount' => $created->amount,
            'starts_at' => $created->starts_at->toIso8601String(),
        ]);

        return $created;
    }

    /**
     * The price in force now in every active currency (null where it cannot be sold), YER first.
     *
     * @return list<array{currency: string, amount: string|null, regular_amount: string|null}>
     */
    public function currentPrices(Product $product): array
    {
        $codes = Currency::query()->where('is_active', true)->orderByRaw('code = ? desc', [self::BASE_CURRENCY])->orderBy('code')->pluck('code');

        return $codes->map(function (string $code) use ($product): array {
            $paid = $this->effectivePrice($product, $code)?->amount;
            $regular = $this->regularPrice($product, $code)?->amount;

            return [
                'currency' => $code,
                'amount' => $paid,
                // D-165: the price struck through while a discount runs, otherwise null.
                'regular_amount' => $paid !== null && $regular !== null && bccomp((string) $paid, (string) $regular, 2) < 0 ? $regular : null,
            ];
        })->values()->all();
    }

    private function decimals(string $currency): int
    {
        return (int) (Currency::query()->where('code', $currency)->value('decimal_places') ?? 2);
    }

    private function assertAmount(string $amount, int $decimals): void
    {
        $pattern = $decimals > 0 ? '/^\d{1,16}(\.\d{1,'.$decimals.'})?$/' : '/^\d{1,16}$/';

        if (! preg_match($pattern, $amount) || bccomp($amount, '0', $decimals) <= 0) {
            throw $this->invalid('amount', __('catalog.price_amount_invalid', ['decimals' => $decimals]));
        }
    }

    private function invalid(string $field, string $message): ApiException
    {
        return new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [$field => [$message]]);
    }
}
