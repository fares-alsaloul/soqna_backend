<?php

namespace Tests\Feature\Api;

use Illuminate\Routing\Middleware\ThrottleRequests;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Shipping\Models\DeliveryZone;
use Tests\Feature\Auth\AuthTestCase;

/**
 * P26 security review: negative, zero, malformed and oversized amounts or quantities are refused with 422 on
 * every field that takes one, and nothing is stored. (Payout amounts, COD collection, transfer verification and
 * wallet adjustments have their own tests: PayoutRequestTest, CodPaymentTest, WalletTransferTest, CommissionApiTest.)
 */
class AmountTamperingTest extends AuthTestCase
{
    // (Leading or trailing spaces are trimmed by Laravel before validation, so " 5" is simply 5.)
    private const BAD_AMOUNTS = ['-1', '-0.5', 'abc', '1e5', '1,000', '0x10', '99999999999999999999'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_money_fields_refuse_negative_and_malformed_values(): void
    {
        $admin = $this->userWithRoles(['system_admin']);
        $product = Product::factory()->create();
        $zone = DeliveryZone::factory()->create();
        $expires = now()->addDays(10)->toIso8601String();

        $cases = [
            'product price' => fn (string $v) => ["/api/v1/admin/products/{$product->public_id}/prices", ['currency' => 'YER', 'amount' => $v]],
            'exchange rate' => fn (string $v) => ['/api/v1/admin/base-exchange-rates', ['currency' => 'SAR', 'yer_per_unit' => $v, 'source' => 'test', 'expires_at' => $expires]], // D-163
            'delivery fee' => fn (string $v) => ["/api/v1/admin/delivery-zones/{$zone->id}/fees", ['currency' => 'YER', 'amount' => $v]],
            'payout fee' => fn (string $v) => ['/api/v1/admin/payout-fee-rules', ['method_type' => 'bank', 'currency' => 'YER', 'fee_type' => 'fixed', 'fee_value' => $v]],
            'conversion fee' => fn (string $v) => ['/api/v1/admin/currency-conversion-fee-rules', ['from_currency' => 'YER', 'to_currency' => 'SAR', 'fee_type' => 'percentage', 'fee_value' => $v]],
            'fixed commission' => fn (string $v) => ['/api/v1/admin/commission-rules', ['product_id' => $product->public_id, 'commission_type' => 'fixed', 'base_amount_yer' => $v]],
        ];

        $accepted = [];
        foreach ($cases as $name => $request) {
            foreach (self::BAD_AMOUNTS as $value) {
                [$url, $body] = $request($value);
                $status = $this->actingAsStaff($admin)->postJson($url, $body)->status();
                if ($status !== 422) {
                    $accepted[] = "{$name} '{$value}': {$status}";
                }
            }
        }
        $this->assertSame([], $accepted);
        $this->assertDatabaseCount('product_prices', 0);
        $this->assertDatabaseCount('exchange_rates', 0);
        $this->assertDatabaseCount('payout_fee_rules', 0);

        // A percentage above 100 is refused too.
        $this->actingAsStaff($admin)->postJson('/api/v1/admin/currency-conversion-fee-rules', ['from_currency' => 'YER', 'to_currency' => 'SAR', 'fee_type' => 'percentage', 'fee_value' => '100.01'])->assertUnprocessable();
    }

    public function test_quantities_refuse_zero_negative_and_huge_values(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['status' => ProductStatus::Active]);

        foreach ([-1, -100, 100000, 'two'] as $quantity) {
            $this->bearer($customer)->putJson("/api/v1/cart/items/{$product->public_id}", ['quantity' => $quantity])
                ->assertUnprocessable();
        }
        $this->assertDatabaseCount('cart_items', 0);
        // 0 is the documented way to remove a line: accepted, and nothing is stored.
        $this->bearer($customer)->putJson("/api/v1/cart/items/{$product->public_id}", ['quantity' => 0])->assertOk();
        $this->assertDatabaseCount('cart_items', 0);

        $admin = $this->userWithRoles(['system_admin']);
        foreach ([0, 2000000, 'x'] as $quantity) {
            $this->actingAsStaff($admin)->withHeader('Idempotency-Key', 'adjust-'.$quantity.'-'.uniqid())
                ->postJson('/api/v1/admin/inventory/adjustments', ['type' => 'adjustment', 'product_id' => $product->public_id, 'warehouse_id' => 1, 'quantity' => $quantity, 'reason' => 'test'])
                ->assertUnprocessable();
        }
    }
}
