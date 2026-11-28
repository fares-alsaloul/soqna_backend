<?php

namespace Modules\Orders\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'product_id' => Product::factory(),
            'sku' => fake()->lexify(str_repeat('?', 12)),
            'product_name' => fake()->lexify(str_repeat('?', 12)),
            'unit_price' => '100.00',
            'unit_discount' => 0,
            'quantity' => 1,
            'line_total' => '100.00',
            'returned_quantity' => 0,
            'referral_attribution_id' => null,
            'commission_rule_id' => null,
            'commission_type' => null,
            'commission_rate_percent' => null,
            'commission_base_amount' => null,
            'commission_unit_amount' => null,
            'commission_amount_source' => null,
            'commission_exchange_rate_id' => null,
            'commission_exchange_rate' => null,
        ];
    }
}
