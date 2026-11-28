<?php

namespace Modules\Orders\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Shipping\Models\DeliveryZone;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => OrderStatus::cases()[0],
            'payment_method' => OrderPaymentMethod::cases()[0],
            'currency' => 'YER',
            'locale' => 'ar',
            'items_subtotal' => '10000.00',
            'discount_amount' => 0,
            'delivery_fee' => '1000.00',
            'grand_total' => '11000.00', // = subtotal − discount + delivery (orders CHECK)
            'delivery_zone_id' => DeliveryZone::factory(),
            'customer_confirmed_by' => null,
            'customer_confirmed_at' => null,
            'cancelled_by' => null,
            'cancelled_at' => null,
            'cancellation_reason' => null,
            'placed_at' => now(),
        ];
    }
}
