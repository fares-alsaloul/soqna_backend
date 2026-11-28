<?php

namespace Tests\Feature\Payouts;

use Illuminate\Support\Facades\DB;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Payouts\Enums\PayoutFeeRuleFeeType as FeeType;
use Modules\Payouts\Enums\PayoutFeeRuleMethodType;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Payouts\Services\PayoutFeeService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Services\LedgerService;

/** P17 batch 2: preview, request, hold and allocation (prompt tests 15 and 16; D-09, D-15, D-16, D-56, D-120 to D-125). */
class PayoutRequestTest extends PayoutTestCase
{
    public function test_prompt_15_a_partial_payout_holds_the_amount_and_allocates_oldest_first(): void
    {
        $this->earn();
        $this->feeRule();

        $this->requestPayout(['request_type' => 'partial', 'amount' => '900'])->assertCreated()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.gross_amount', ['amount' => '900.00', 'currency' => 'YER'])
            ->assertJsonPath('data.payout_fee', ['amount' => '100.00', 'currency' => 'YER'])
            ->assertJsonPath('data.net_amount', ['amount' => '800.00', 'currency' => 'YER']);

        $this->assertSame(['available' => '400.00', 'reserved' => '900.00'], array_intersect_key($this->wallet(), ['available' => 1, 'reserved' => 1]));
        // pot (600, older id) fully, then 300 of pan (700): never more than a commission's net
        $this->assertSame(['600.00', '300.00'], DB::table('payout_request_items')->orderBy('id')->pluck('amount')->map(fn ($a) => (string) $a)->all());
        $this->assertDatabaseHas('reseller_wallet_transactions', ['entry_type' => Entry::PayoutReserved->value, 'amount' => 900]);

        // A second payout takes what is left of pan only.
        $this->requestPayout(['request_type' => 'partial', 'amount' => '400'])->assertCreated();
        $this->assertSame(['600.00', '300.00', '400.00'], DB::table('payout_request_items')->orderBy('id')->pluck('amount')->map(fn ($a) => (string) $a)->all());
        $this->assertSame('0.00', $this->wallet()['available']);
    }

    public function test_full_payout_takes_the_whole_available_balance_decided_by_the_server(): void
    {
        $this->earn();
        $this->feeRule();

        $this->requestPayout(['request_type' => 'full', 'amount' => '5', 'net_amount' => '99999', 'gross_amount' => '1'])->assertCreated()
            ->assertJsonPath('data.request_type', 'full')
            ->assertJsonPath('data.gross_amount', ['amount' => '1300.00', 'currency' => 'YER'])
            ->assertJsonPath('data.net_amount', ['amount' => '1200.00', 'currency' => 'YER']);
        $this->assertSame('0.00', $this->wallet()['available']);
    }

    public function test_preview_shows_the_figures_and_holds_nothing(): void
    {
        $this->earn();
        $this->feeRule(type: 'percentage', value: '2.5', min: '1000');

        $this->bearer($this->marketer)->postJson('/api/v1/payouts/preview', ['currency' => 'YER', 'request_type' => 'full', 'payout_account_id' => $this->account->id])->assertOk()
            ->assertJsonPath('data.gross_amount', ['amount' => '1300', 'currency' => 'YER'])
            ->assertJsonPath('data.payout_fee', ['amount' => '33', 'currency' => 'YER']) // 2.5% of 1300 = 32.5, half-up
            ->assertJsonPath('data.net_amount', ['amount' => '1267', 'currency' => 'YER'])
            ->assertJsonPath('data.min_amount', ['amount' => '1000.00', 'currency' => 'YER']);
        $this->assertSame('1300.00', $this->wallet()['available']);
        $this->assertSame(0, PayoutRequest::query()->count());

        $this->bearer($this->marketer)->postJson('/api/v1/payouts/preview', ['currency' => 'YER', 'request_type' => 'partial', 'amount' => '999', 'payout_account_id' => $this->account->id])
            ->assertUnprocessable()->assertJsonPath('code', 'PAYOUT_BELOW_MINIMUM');
    }

    public function test_prompt_16_idempotency_limits_and_pending_balances(): void
    {
        $this->earn();
        $this->feeRule();

        $first = $this->requestPayout(['request_type' => 'partial', 'amount' => '500'], 'same-payout-key-001')->assertCreated()->json('data.id');
        $this->assertSame($first, $this->requestPayout(['request_type' => 'partial', 'amount' => '500'], 'same-payout-key-001')->assertOk()->json('data.id'));
        $this->assertSame(1, PayoutRequest::query()->count());

        $this->requestPayout(['request_type' => 'partial', 'amount' => '801'])->assertUnprocessable()->assertJsonPath('code', 'INSUFFICIENT_AVAILABLE_BALANCE');
        $this->requestPayout(['request_type' => 'partial', 'amount' => '10.5'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->requestPayout(['request_type' => 'partial'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->requestPayout(['request_type' => 'other', 'amount' => '1'])->assertUnprocessable()->assertJsonValidationErrors('request_type');

        // Pending or approved commissions cannot be withdrawn: a new delivered order adds approved, not available.
        $this->collect($this->order([$this->pot->id => 1]));
        $this->assertSame('300.00', $this->wallet()['approved']);
        $this->requestPayout(['request_type' => 'partial', 'amount' => '900'])->assertUnprocessable()->assertJsonPath('code', 'INSUFFICIENT_AVAILABLE_BALANCE');

        $this->bearer($this->marketer)->postJson('/api/v1/payouts', ['currency' => 'YER', 'request_type' => 'full', 'payout_account_id' => $this->account->id])
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');
    }

    public function test_d56_no_payout_while_the_balance_is_negative(): void
    {
        $this->earn();
        $this->feeRule();
        app(LedgerService::class)->post($this->profile->id, 'YER', Entry::Clawback, 'available', null, '1500', 'test-clawback');

        $this->requestPayout(['request_type' => 'full'])->assertConflict()->assertJsonPath('code', 'WALLET_BALANCE_NEGATIVE');
        app(LedgerService::class)->post($this->profile->id, 'YER', Entry::Adjustment, null, 'available', '200', 'test-settle'); // settled to 0
    }

    public function test_d120_no_rule_no_payout_and_inactive_accounts_are_refused(): void
    {
        $this->earn();

        $this->requestPayout(['request_type' => 'full'])->assertUnprocessable()->assertJsonValidationErrors('payout_currency');
        $this->feeRule(method: PayoutFeeRuleMethodType::EWallet); // another method only
        $this->requestPayout(['request_type' => 'full'])->assertUnprocessable()->assertJsonValidationErrors('payout_currency');

        $this->feeRule();
        $this->account->forceFill(['is_active' => false, 'is_default' => false])->save();
        $this->requestPayout(['request_type' => 'full'])->assertUnprocessable()->assertJsonValidationErrors('payout_account_id');
        $this->assertSame('1300.00', $this->wallet()['available']);
    }

    public function test_d16_payout_in_another_currency_fixes_the_rate_and_fees(): void
    {
        $this->earn();
        $this->feeRule('SAR', 'fixed', '1');
        $this->actingAs($this->admin);
        app(PayoutFeeService::class)->addConversionRule('YER', 'SAR', FeeType::Percentage, '2', null, $this->admin);
        $this->app['auth']->forgetGuards();

        $id = $this->requestPayout(['request_type' => 'full', 'payout_currency' => 'SAR'])->assertCreated()
            ->assertJsonPath('data.exchange_rate', '0.006700000000')
            ->assertJsonPath('data.converted_amount', ['amount' => '8.71', 'currency' => 'SAR']) // 1300 × 0.0067
            ->assertJsonPath('data.conversion_fee', ['amount' => '0.17', 'currency' => 'SAR'])   // 2% of 8.71
            ->assertJsonPath('data.payout_fee', ['amount' => '1.00', 'currency' => 'SAR'])
            ->assertJsonPath('data.net_amount', ['amount' => '7.54', 'currency' => 'SAR'])
            ->json('data.id');

        $this->actingAs($this->admin);
        app(ExchangeRateService::class)->record('YER', 'SAR', '0.0100', 'x', null, now()->addDays(30));
        $this->app['auth']->forgetGuards();
        $this->bearer($this->marketer)->getJson("/api/v1/payouts/{$id}")->assertJsonPath('data.converted_amount.amount', '8.71');
        $this->assertNotNull(PayoutRequest::query()->value('exchange_rate_id'));
    }

    public function test_no_rate_is_refused_before_any_hold(): void
    {
        $this->earn();
        $this->feeRule('USD', 'fixed', '1');
        DB::table('exchange_rates')->where('to_currency', 'USD')->update(['expires_at' => now()->subMinute()]);

        $this->requestPayout(['request_type' => 'full', 'payout_currency' => 'USD'])->assertUnprocessable()->assertJsonPath('code', 'EXCHANGE_RATE_UNAVAILABLE');
        $this->assertSame(['available' => '1300.00', 'reserved' => '0.00'], array_intersect_key($this->wallet(), ['available' => 1, 'reserved' => 1]));
    }

    public function test_marketers_see_only_their_own_payouts(): void
    {
        $this->earn();
        $this->feeRule();
        $id = $this->requestPayout(['request_type' => 'partial', 'amount' => '500'])->json('data.id');

        $this->bearer($this->marketer)->getJson('/api/v1/payouts')->assertOk()->assertJsonCount(1, 'data');
        $this->bearer($this->marketer)->getJson("/api/v1/payouts/{$id}")->assertOk()->assertJsonCount(1, 'data.items');

        $other = $this->userWithRoles(['customer', 'reseller']);
        $app = ResellerApplication::factory()->create(['user_id' => $other->id, 'status' => ResellerApplicationStatus::Approved]);
        ResellerProfile::factory()->create(['user_id' => $other->id, 'application_id' => $app->id, 'status' => ResellerProfileStatus::Active]);
        $this->bearer($other)->getJson('/api/v1/payouts')->assertJsonCount(0, 'data');
        $this->bearer($other)->getJson("/api/v1/payouts/{$id}")->assertNotFound();
        $this->bearer($other)->postJson('/api/v1/payouts', ['currency' => 'YER', 'request_type' => 'full', 'payout_account_id' => $this->account->id], ['Idempotency-Key' => 'other-marketer-key-1'])
            ->assertUnprocessable(); // not their wallet nor account
        $this->bearer($this->customer)->getJson('/api/v1/payouts')->assertForbidden();
    }
}
