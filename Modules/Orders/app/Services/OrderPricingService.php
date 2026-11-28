<?php

namespace Modules\Orders\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PublicCatalog;
use Modules\Currency\Models\Currency;
use Modules\Inventory\Services\StockAvailability;
use Modules\Payments\Services\ReceivingWalletService;
use Modules\Settings\Services\StoreSettings;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;

/**
 * Every amount of a cart or order, computed on the server only (P13). Anything the client sends as a price or total
 * is ignored. One currency per cart and order (D-28): the unified price (PricingService, D-80), delivery fee by zone
 * (D-29), no tax (D-32), discount 0 (D-33), goods and delivery kept apart (D-91).
 * Amounts are decimal strings at the currency's precision; nothing is rounded because prices and fees are entered at
 * that precision already.
 */
class OrderPricingService
{
    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly DeliveryFeeService $fees,
        private readonly StockAvailability $availability,
        private readonly StoreSettings $settings,
    ) {}

    /**
     * Lines of the cart with their problem, if any: product_not_available, price_not_available, insufficient_stock.
     *
     * @return list<array{item: CartItem, product: Product|null, unit_price: string|null, line_total: string|null, problem: string|null}>
     */
    public function lines(Cart $cart): array
    {
        $cart->loadMissing('cartItems');
        $currency = $cart->currency;
        $ids = $cart->cartItems->pluck('product_id')->all();

        // Unified price and available units in one query (no N+1).
        $products = Product::query()
            ->select('products.*')
            ->selectSub($this->catalog->priceSubQuery($currency), 'current_price')
            ->selectSub($this->availability->subQuery(), 'available_units')
            ->whereKey($ids)
            ->with($this->catalog->relations())
            ->get()
            ->keyBy('id');
        $visible = $this->catalog->visibleCategories()->pluck('id')->flip();
        $decimals = $this->decimals($currency);

        $lines = [];
        foreach ($cart->cartItems->sortBy('id') as $item) {
            $product = $products->get($item->product_id);
            $price = $product?->getAttribute('current_price');
            $problem = match (true) {
                $product === null || $product->status !== ProductStatus::Active || ! $visible->has($product->category_id) => 'product_not_available',
                $price === null => 'price_not_available',
                (int) $product->getAttribute('available_units') < $item->quantity => 'insufficient_stock',
                default => null,
            };

            $lines[] = [
                'item' => $item,
                'product' => $product,
                'unit_price' => $price === null ? null : bcadd((string) $price, '0', $decimals),
                'line_total' => $price === null ? null : bcmul((string) $price, (string) $item->quantity, $decimals),
                'problem' => $problem,
            ];
        }

        return $lines;
    }

    /**
     * Totals for checkout. Throws when an item cannot be ordered or the zone has no fee in the currency.
     *
     * @return array{currency: string, lines: list<array<string, mixed>>, items_subtotal: string, discount_amount: string,
     *     delivery_fee: string, grand_total: string, delivery_zone: DeliveryZone, payment_methods: array{cod: bool, wallet_transfer: bool}}
     */
    public function quote(Cart $cart, Address $address): array
    {
        $lines = $this->lines($cart);
        if ($lines === []) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['cart' => [__('orders.cart_empty')]]);
        }

        foreach ($lines as $line) {
            match ($line['problem']) {
                'product_not_available' => throw new ApiException('PRODUCT_NOT_AVAILABLE', 422, 'catalog.product_not_available'),
                'price_not_available' => throw new ApiException('PRICE_NOT_AVAILABLE', 422, 'catalog.price_not_available'),
                'insufficient_stock' => throw new ApiException('INSUFFICIENT_STOCK', 409, 'inventory.insufficient_stock'),
                default => null,
            };
        }

        $currency = $cart->currency;
        $decimals = $this->decimals($currency);
        /** @var DeliveryZone $zone */
        $zone = $address->deliveryZone;
        $fee = $this->fees->requireFee($zone, $currency);

        $subtotal = '0';
        foreach ($lines as $line) {
            $subtotal = bcadd($subtotal, (string) $line['line_total'], $decimals);
        }
        $discount = bcadd('0', '0', $decimals); // D-33, D-97: no discount in the first release.
        $delivery = bcadd((string) $fee->amount, '0', $decimals);
        $total = bcadd(bcsub($subtotal, $discount, $decimals), $delivery, $decimals);

        return [
            'currency' => $currency,
            'lines' => $lines,
            'items_subtotal' => $subtotal,
            'discount_amount' => $discount,
            'delivery_fee' => $delivery,
            'grand_total' => $total,
            'delivery_zone' => $zone,
            'payment_methods' => [
                'cod' => $this->codAllowed($currency, $total),
                'wallet_transfer' => $this->walletTransferAvailable($currency),
            ],
        ];
    }

    /** D-53: the optional COD limit per currency (orders.cod_max_amount = {"YER": "500000", …}); unset = no limit. */
    public function codAllowed(string $currency, string $total): bool
    {
        $limits = $this->settings->raw('orders.cod_max_amount');
        $limit = is_array($limits) ? ($limits[$currency] ?? null) : null;

        return ! is_numeric($limit) || bccomp($total, (string) $limit, 4) <= 0;
    }

    /** D-87, D-102: wallet transfer only while at least one active receiving wallet accepts the order currency. */
    public function walletTransferAvailable(string $currency): bool
    {
        return app(ReceivingWalletService::class)->availableFor($currency);
    }

    public function decimals(string $currency): int
    {
        return (int) (Currency::query()->where('code', $currency)->value('decimal_places') ?? 2);
    }
}
