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
use Modules\Catalog\Support\ProductCacheVersion;

/**
 * Product discounts (D-165, permission prices.manage). A discount is a lower YER price for a period;
 * other currencies follow the exchange rate like the regular price (D-164). One discount at a time:
 * a new one stops any discount that is running or scheduled. Rows are never deleted.
 */
class ProductDiscountService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PricingService $pricing,
        private readonly ProductService $products,
    ) {}

    public function create(Product $product, string $saleAmountYer, ?DateTimeInterface $startsAt, ?DateTimeInterface $endsAt): ProductDiscount
    {
        $this->products->assertNotArchived($product);

        $now = CarbonImmutable::now()->startOfSecond();
        $start = $startsAt === null ? $now : CarbonImmutable::instance($startsAt)->startOfSecond();
        $end = $endsAt === null ? null : CarbonImmutable::instance($endsAt)->startOfSecond();

        if ($start->lessThan($now)) {
            throw $this->invalid('starts_at', __('catalog.discount_start_in_past'));
        }
        if ($end !== null && ! $end->greaterThan($start)) {
            throw $this->invalid('ends_at', __('catalog.discount_end_before_start'));
        }
        if (! preg_match('/^[1-9]\d{0,15}$/', $saleAmountYer)) {
            throw $this->invalid('sale_amount_yer', __('catalog.discount_amount_invalid'));
        }
        $regular = $this->pricing->regularPrice($product, PricingService::BASE_CURRENCY, $start);
        if ($regular === null) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'catalog.discount_needs_price');
        }
        if (bccomp($saleAmountYer, (string) $regular->amount, 2) >= 0) {
            throw $this->invalid('sale_amount_yer', __('catalog.discount_not_lower', ['price' => bcadd((string) $regular->amount, '0', 0)]));
        }

        [$discount, $replaced] = DB::transaction(function () use ($product, $saleAmountYer, $start, $end): array {
            Product::query()->whereKey($product->id)->lockForUpdate()->first();

            // A new discount replaces any that would still apply from its start.
            $replaced = [];
            $open = ProductDiscount::query()->where('product_id', $product->id)
                ->whereNull('stopped_at')
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $start))
                ->lockForUpdate()->get();
            foreach ($open as $old) {
                $old->forceFill([
                    'stopped_at' => $old->starts_at->greaterThan($start) ? $old->starts_at : $start,
                    'stopped_by' => auth()->id(),
                ])->save();
                $replaced[] = $old->id;
            }

            $discount = new ProductDiscount;
            $discount->forceFill([
                'product_id' => $product->id,
                'sale_amount_yer' => $saleAmountYer,
                'starts_at' => $start,
                'ends_at' => $end,
                'created_by' => auth()->id(),
            ])->save();

            return [$discount, $replaced];
        });

        ProductCacheVersion::bump($product->id);
        $this->audit->record('products.discount.created', $product, after: [
            'discount_id' => $discount->id,
            'sale_amount_yer' => $saleAmountYer,
            'regular_amount_yer' => (string) $regular->amount,
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end?->toIso8601String(),
            'replaced' => $replaced,
        ]);

        return $discount->refresh();
    }

    /** Ends a running or scheduled discount now. An ended one cannot be stopped again (409). */
    public function stop(ProductDiscount $discount): ProductDiscount
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $ends = $discount->endsAt();
        if ($ends !== null && ! $ends->greaterThan($now)) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'catalog.discount_already_ended');
        }

        $discount->forceFill([
            'stopped_at' => $discount->starts_at->greaterThan($now) ? $discount->starts_at : $now,
            'stopped_by' => auth()->id(),
        ])->save();

        ProductCacheVersion::bump($discount->product_id);
        $this->audit->record('products.discount.stopped', $discount->product, after: [
            'discount_id' => $discount->id,
            'stopped_at' => $discount->stopped_at?->toIso8601String(),
        ]);

        return $discount->refresh();
    }

    private function invalid(string $field, string $message): ApiException
    {
        return new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [$field => [$message]]);
    }
}
