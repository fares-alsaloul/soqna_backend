<?php

namespace Modules\Payouts\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Commissions\Models\Commission;
use Modules\Payouts\Enums\PayoutRequestItemStatus;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Payouts\Models\PayoutRequestItem;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PayoutRequestItem>
 */
class PayoutRequestItemFactory extends Factory
{
    protected $model = PayoutRequestItem::class;

    public function definition(): array
    {
        return [
            'payout_request_id' => PayoutRequest::factory(),
            'commission_id' => Commission::factory(),
            'amount' => '100.00',
            'status' => PayoutRequestItemStatus::cases()[0],
        ];
    }
}
