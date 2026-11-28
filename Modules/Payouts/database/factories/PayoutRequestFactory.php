<?php

namespace Modules\Payouts\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payouts\Enums\PayoutRequestRequestType;
use Modules\Payouts\Enums\PayoutRequestStatus;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Models\ResellerWallet;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PayoutRequest>
 */
class PayoutRequestFactory extends Factory
{
    protected $model = PayoutRequest::class;

    public function definition(): array
    {
        return [
            'reseller_profile_id' => ResellerProfile::factory(),
            'wallet_id' => ResellerWallet::factory(),
            'payout_account_id' => ResellerPayoutAccount::factory(),
            'request_type' => PayoutRequestRequestType::cases()[0],
            'status' => PayoutRequestStatus::cases()[0],
            'wallet_currency' => 'YER',
            'gross_amount' => '100.00',
            'payout_currency' => 'YER',
            'exchange_rate_id' => null,
            'exchange_rate' => null,
            'converted_amount' => '100.00',
            'conversion_fee' => 0,
            'payout_fee' => 0,
            'net_amount' => '100.00',
            'idempotency_key' => fake()->unique()->lexify(str_repeat('?', 12)),
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
            'paid_at' => null,
            'failed_at' => null,
            'failure_reason' => null,
        ];
    }
}
