<?php

namespace Modules\Orders\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Cart;
use Modules\Cart\Services\CartService;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Events\CommissionAmountUnavailable;
use Modules\Orders\Events\OrderPlaced;
use Modules\Orders\Events\ReferralAttributedToOrder;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Payments\Services\PaymentService;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Models\ReferralVisitor;
use Modules\Referrals\Services\AttributionService;
use Modules\Referrals\Services\CommissionRuleResolver;
use Modules\Resellers\Services\ResellerEligibility;
use Modules\Shipping\Services\ShipmentService;
use Modules\Users\Models\Address;

/**
 * Places an order from the cart (P13). The store is always the seller and delivers (D-01).
 *
 * In one transaction: server-side totals (OrderPricingService), stock reservation per line (StockService),
 * product, price and address snapshots, and for each attributed line the attribution and the commission per unit
 * frozen at this moment (D-22). Nothing later (price, rule, rate or address change) alters an order.
 *
 * Attribution per line (D-55, D-93, D-94): the attribution in force for this buyer and product; the marketer must be
 * eligible now; the buyer's own link never counts (D-13, D-85). No commission amount (paused rule, no exchange rate)
 * keeps the attribution without a commission and alerts the administration (BR-027).
 *
 * The Idempotency-Key is stored hashed per user (orders.checkout_key): the same key returns the same order.
 */
class CheckoutService
{
    public function __construct(
        private readonly CartService $carts,
        private readonly OrderPricingService $pricing,
        private readonly StockService $stock,
        private readonly AttributionService $attribution,
        private readonly CommissionRuleResolver $commissions,
        private readonly ResellerEligibility $eligibility,
        private readonly PaymentService $payments,
        private readonly ShipmentService $shipments,
    ) {}

    /**
     * $cart: the cart to order from; the user's own cart when null. A guest checkout passes the device's guest
     * cart (D-166), which is emptied like any other.
     *
     * @return array{order: Order, created: bool}
     */
    public function place(User $user, Address $address, OrderPaymentMethod $method, string $currency, string $idempotencyKey, ?string $expectedTotal, ?ReferralVisitor $visitor, ?Cart $cart = null): array
    {
        $key = hash('sha256', $user->id.':'.$idempotencyKey);
        $existing = Order::query()->where('checkout_key', $key)->first();
        if ($existing !== null) {
            return ['order' => $existing, 'created' => false];
        }

        $cart ??= $this->carts->cartFor($user);
        if ($cart->currency !== $currency) {
            throw new ApiException('CART_CURRENCY_MISMATCH', 422, 'cart.currency_mismatch');
        }

        $quote = $this->pricing->quote($cart, $address);

        if ($expectedTotal !== null && bccomp($expectedTotal, $quote['grand_total'], 4) !== 0) {
            throw new ApiException('ORDER_TOTAL_MISMATCH', 409, 'orders.total_mismatch', errors: [
                'grand_total' => [$quote['grand_total'].' '.$quote['currency']],
            ]);
        }
        if ($method === OrderPaymentMethod::Cod && ! $quote['payment_methods']['cod']) {
            throw new ApiException('COD_LIMIT_EXCEEDED', 422, 'orders.cod_limit_exceeded');
        }
        if ($method === OrderPaymentMethod::WalletTransfer && ! $quote['payment_methods']['wallet_transfer']) {
            throw new ApiException('PAYMENT_METHOD_NOT_AVAILABLE', 422, 'payments.method_not_available');
        }

        $locale = in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'ar';
        $status = $method === OrderPaymentMethod::Cod ? OrderStatus::Confirmed : OrderStatus::PendingPayment;
        $attributed = [];
        $missingCommission = [];

        try {
            $order = DB::transaction(function () use ($user, $address, $method, $quote, $key, $locale, $status, $visitor, $cart, &$attributed, &$missingCommission): Order {
                $order = new Order;
                $order->forceFill([
                    'checkout_key' => $key,
                    'user_id' => $user->id,
                    'status' => $status,
                    'payment_method' => $method,
                    'currency' => $quote['currency'],
                    'locale' => $locale,
                    'items_subtotal' => $quote['items_subtotal'],
                    'discount_amount' => $quote['discount_amount'],
                    'delivery_fee' => $quote['delivery_fee'],
                    'grand_total' => $quote['grand_total'],
                    'delivery_zone_id' => $quote['delivery_zone']->id,
                    'placed_at' => now(),
                ])->save();

                $links = [];
                foreach ($quote['lines'] as $line) {
                    /** @var Product $product */
                    $product = $line['product'];
                    $item = $this->item($order, $product, $line, $locale);

                    $referral = $this->referralFor($product, $user, $visitor);
                    if ($referral !== null) {
                        [$attribution, $link] = $referral;
                        $item->forceFill(['referral_attribution_id' => $attribution]);
                        $commission = $this->commissions->activeFor($product, $quote['currency']);
                        if ($commission === null) {
                            $missingCommission[] = $product->id;
                        } else {
                            $item->forceFill([
                                'commission_rule_id' => $commission['rule_id'],
                                'commission_type' => $commission['type'],
                                'commission_rate_percent' => $commission['rate_percent'],
                                'commission_base_amount' => $commission['base_amount'],
                                'commission_unit_amount' => $commission['unit_amount'],
                                'commission_amount_source' => $commission['source'],
                                'commission_exchange_rate_id' => $commission['exchange_rate_id'],
                                'commission_exchange_rate' => $commission['exchange_rate'],
                            ]);
                        }
                        $links[$link] = true;
                    }

                    $item->save();
                    if ($item->referral_attribution_id !== null) {
                        $attributed[] = $item->id;
                    }

                    $this->stock->reserve($item); // INSUFFICIENT_STOCK rolls the whole order back.
                }

                foreach (array_keys($links) as $linkId) {
                    ReferralLink::query()->whereKey($linkId)->increment('orders_count');
                }

                DB::table('order_address_snapshots')->insert([
                    'order_id' => $order->id,
                    'recipient_name' => $address->recipient_name,
                    'phone' => $address->phone,
                    'city' => $quote['delivery_zone']->city,
                    'area' => $quote['delivery_zone']->area,
                    'address_line' => $address->address_line,
                    'landmark' => $address->landmark,
                    'latitude' => $address->latitude,
                    'longitude' => $address->longitude,
                    'created_at' => now(),
                ]);

                DB::table('order_status_history')->insert([
                    'order_id' => $order->id, 'from_status' => null, 'to_status' => $status->value,
                    'actor_id' => $user->id, 'reason' => null, 'created_at' => now(),
                ]);

                $this->payments->openFor($order, $user); // the payment always exists with its order (P14)
                $this->shipments->openFor($order, $user); // and its shipment, delivered by the store (P15, D-01)
                $this->carts->clear($cart);

                return $order;
            });
        } catch (QueryException $e) {
            // A parallel request with the same Idempotency-Key created the order first.
            $raced = Order::query()->where('checkout_key', $key)->first();
            if ($raced !== null) {
                return ['order' => $raced, 'created' => false];
            }
            throw $e;
        }

        OrderPlaced::dispatch($order);
        foreach ($attributed as $itemId) {
            ReferralAttributedToOrder::dispatch($order, $itemId);
        }
        foreach ($missingCommission as $productId) {
            CommissionAmountUnavailable::dispatch($order, $productId);
        }

        return ['order' => $order, 'created' => true];
    }

    /** @param  array<string, mixed>  $line */
    private function item(Order $order, Product $product, array $line, string $locale): OrderItem
    {
        $translations = $product->productTranslations()->whereIn('locale', [$locale, 'ar'])->get();
        /** @var ProductTranslation|null $t */
        $t = $translations->firstWhere('locale', $locale) ?? $translations->firstWhere('locale', 'ar');

        $item = new OrderItem;
        $item->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'sku' => $product->sku,
            'product_name' => mb_substr((string) ($t->name ?? $product->sku), 0, 255),
            'unit_price' => $line['unit_price'],
            'unit_discount' => 0,
            'quantity' => $line['item']->quantity,
            'line_total' => $line['line_total'],
        ]);

        return $item;
    }

    /** @return array{0: int, 1: int}|null [attribution id, link id] when the line is attributed to an eligible marketer */
    private function referralFor(Product $product, User $buyer, ?ReferralVisitor $visitor): ?array
    {
        $attribution = $this->attribution->current($product, $buyer, $visitor);
        if ($attribution === null) {
            return null;
        }

        $link = ReferralLink::query()->with('resellerProfile.user')->find($attribution->referral_link_id);
        $marketer = $link?->resellerProfile?->user;

        // D-13, D-85: never the buyer's own link. D-55: the marketer must be eligible when the order is created.
        if ($marketer === null || $marketer->id === $buyer->id || ! $this->eligibility->isActive($marketer)) {
            return null;
        }

        return [$attribution->id, $link->id];
    }
}
