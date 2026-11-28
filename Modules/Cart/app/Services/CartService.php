<?php

namespace Modules\Cart\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Currency\Models\Currency;
use Modules\Inventory\Services\StockService;

/**
 * Carts (P13). One cart per signed-in user, or per guest device (D-166): a guest cart is keyed by the SHA-256 of a
 * random token the device keeps, so the token itself is never stored. One currency per cart (D-28): switching the
 * currency re-prices every item, it never mixes. No marketer or price is stored here; prices are read on the server
 * and the attribution is resolved at checkout (BR-052).
 */
class CartService
{
    public const MAX_QUANTITY = 100;

    /** A guest cart token: random, 32 to 128 URL-safe characters (made by the device). */
    public const GUEST_TOKEN_PATTERN = '/^[A-Za-z0-9_-]{32,128}$/';

    public function __construct(private readonly StockService $stock) {}

    public function cartFor(User $user): Cart
    {
        $existing = Cart::query()->where('user_id', $user->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $currency = Currency::query()->where('code', $user->preferred_currency)->where('is_active', true)->value('code') ?? 'YER';

        try {
            $cart = new Cart;
            $cart->forceFill(['user_id' => $user->id, 'currency' => $currency])->save();

            return $cart;
        } catch (QueryException $e) {
            return Cart::query()->where('user_id', $user->id)->first() ?? throw $e; // created by a parallel request
        }
    }

    /**
     * The guest cart of a device token, created on the first change. Reading an unknown token gives an empty,
     * unsaved cart, so browsing never writes a row. 422 for a malformed token.
     */
    public function guestCart(?string $token, bool $create = true): Cart
    {
        $hash = self::guestHash($token);
        $existing = Cart::query()->where('guest_token_hash', $hash)->first();
        if ($existing !== null) {
            return $existing;
        }
        if (! $create) {
            return (new Cart)->forceFill(['currency' => 'YER'])->setRelation('cartItems', collect());
        }

        try {
            $cart = new Cart;
            $cart->forceFill(['user_id' => null, 'guest_token_hash' => $hash, 'currency' => 'YER'])->save();

            return $cart;
        } catch (QueryException $e) {
            return Cart::query()->where('guest_token_hash', $hash)->first() ?? throw $e;
        }
    }

    public static function guestHash(?string $token): string
    {
        if ($token === null || ! preg_match(self::GUEST_TOKEN_PATTERN, $token)) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'X-Cart-Token' => [__('cart.guest_token_invalid')],
            ]);
        }

        return hash('sha256', $token);
    }

    /**
     * After sign-in: the guest cart's items join the user's cart (the larger quantity wins for a product in both),
     * then the guest cart is deleted. Unknown or empty token: nothing happens.
     */
    public function mergeGuestInto(User $user, ?string $token): Cart
    {
        $cart = $this->cartFor($user);
        if ($token === null || ! preg_match(self::GUEST_TOKEN_PATTERN, $token)) {
            return $cart;
        }
        $guest = Cart::query()->where('guest_token_hash', hash('sha256', $token))->first();
        if ($guest === null) {
            return $cart;
        }

        DB::transaction(function () use ($cart, $guest): void {
            foreach (CartItem::query()->where('cart_id', $guest->id)->get() as $item) {
                $mine = CartItem::query()->firstOrNew(['cart_id' => $cart->id, 'product_id' => $item->product_id]);
                $mine->forceFill(['quantity' => max((int) $mine->quantity, (int) $item->quantity)])->save();
            }
            CartItem::query()->where('cart_id', $guest->id)->delete();
            $guest->delete();
            $cart->touch();
        });

        return $cart->refresh();
    }

    /** Sets an item's quantity (0 removes it). The product must be active and the quantity available now. */
    public function setQuantity(Cart $cart, Product $product, int $quantity): Cart
    {
        if ($quantity < 0 || $quantity > self::MAX_QUANTITY) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'quantity' => [__('orders.quantity_range', ['max' => self::MAX_QUANTITY])],
            ]);
        }

        if ($quantity === 0) {
            return $this->remove($cart, $product);
        }

        if ($product->status !== ProductStatus::Active) {
            throw new ApiException('PRODUCT_NOT_AVAILABLE', 422, 'catalog.product_not_available');
        }
        if ($this->stock->available($product) < $quantity) {
            throw new ApiException('INSUFFICIENT_STOCK', 409, 'inventory.insufficient_stock');
        }

        $item = CartItem::query()->firstOrNew(['cart_id' => $cart->id, 'product_id' => $product->id]);
        $item->forceFill(['quantity' => $quantity])->save();
        $cart->touch();

        return $cart->refresh();
    }

    public function remove(Cart $cart, Product $product): Cart
    {
        CartItem::query()->where('cart_id', $cart->id)->where('product_id', $product->id)->delete();

        return $cart->refresh();
    }

    /** One currency per cart (D-28): the whole cart switches. */
    public function changeCurrency(Cart $cart, string $currency): Cart
    {
        if (! Currency::query()->where('code', $currency)->where('is_active', true)->exists()) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'currency' => [__('catalog.currency_not_active')],
            ]);
        }

        $cart->forceFill(['currency' => $currency])->save();

        return $cart;
    }

    public function clear(Cart $cart): void
    {
        CartItem::query()->where('cart_id', $cart->id)->delete();
    }
}
