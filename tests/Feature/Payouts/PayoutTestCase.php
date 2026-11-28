<?php

namespace Tests\Feature\Payouts;

use Illuminate\Testing\TestResponse;
use Modules\Payouts\Enums\PayoutFeeRuleFeeType as FeeType;
use Modules\Payouts\Enums\PayoutFeeRuleMethodType as Method;
use Modules\Payouts\Enums\ResellerPayoutAccountMethodType;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Payouts\Services\PayoutFeeService;
use Tests\Feature\Commissions\CommissionTestCase;

/**
 * Shared setup for P17: an available commission balance of 1,300 YER (pot 600 + pan 700, the P16 example), a bank
 * payout account, and fee rules entered from the panel. Reconciliation runs after every test (CommissionTestCase).
 */
abstract class PayoutTestCase extends CommissionTestCase
{
    protected ResellerPayoutAccount $account;

    private int $keySeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->account = new ResellerPayoutAccount;
        $this->account->forceFill([
            'reseller_profile_id' => $this->profile->id, 'method_type' => ResellerPayoutAccountMethodType::Bank, 'method_name' => 'بنك الكريمي',
            'account_details_encrypted' => ['account_name' => 'علي', 'account_number' => '3001234567'], 'is_default' => true, 'is_active' => true, 'otp_verified_at' => now(),
        ])->save();
    }

    /** Pot ×2 (600) and pan ×1 (700), collected and past the return window: 1,300 YER available. */
    protected function earn(): void
    {
        $this->collect($this->order([$this->pot->id => 2, $this->pan->id => 1]));
        $this->travel(8)->days();
        $this->artisan('returns:close-windows')->assertSuccessful();
    }

    protected function feeRule(string $currency = 'YER', string $type = 'fixed', string $value = '100', ?string $min = null, Method $method = Method::Bank): void
    {
        $this->actingAs($this->admin);
        app(PayoutFeeService::class)->addPayoutRule($method, $currency, FeeType::from($type), $value, $min, null, $this->admin);
        $this->app['auth']->forgetGuards();
    }

    /** @param  array<string, mixed>  $body */
    protected function requestPayout(array $body, ?string $key = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->bearer($this->marketer)->postJson('/api/v1/payouts', array_merge(['currency' => 'YER', 'payout_account_id' => $this->account->id], $body),
            ['Idempotency-Key' => $key ?? 'payout-key-'.str_pad((string) ++$this->keySeq, 8, '0', STR_PAD_LEFT)]);
    }
}
