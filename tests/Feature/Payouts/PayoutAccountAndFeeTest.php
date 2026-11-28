<?php

namespace Tests\Feature\Payouts;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Tests\Feature\Commissions\CommissionTestCase;

/** P17 batch 1: payout accounts with OTP and encryption (D-25), and fee rules (D-26, D-66, D-120, D-121). */
class PayoutAccountAndFeeTest extends CommissionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // These tests ask for many codes; the resend limits themselves are covered by the P07 OTP tests.
        config(['souqna.otp.resend_cooldowns' => [0], 'souqna.otp.max_per_hour' => 100, 'souqna.otp.max_per_day' => 100]);
    }

    private function code(): string
    {
        $this->travel(61)->seconds(); // the request-otp route allows 5 a minute
        $this->bearer($this->marketer)->postJson('/api/v1/payout-accounts/request-otp')->assertOk();

        return (string) $this->otp->lastCodeFor((string) $this->marketer->phone);
    }

    /** @param  array<string, mixed>  $overrides */
    private function add(array $overrides = []): TestResponse
    {
        return $this->bearer($this->marketer)->postJson('/api/v1/payout-accounts', array_merge([
            'method_type' => 'bank', 'method_name' => 'بنك الكريمي',
            'details' => ['account_name' => 'علي أحمد', 'account_number' => '3001234567', 'bank_name' => 'الكريمي'],
        ], $overrides, ['otp_code' => $this->code()])); // one fresh code per request
    }

    public function test_adding_an_account_needs_otp_and_stores_details_encrypted(): void
    {
        $this->bearer($this->marketer)->postJson('/api/v1/payout-accounts', [
            'method_type' => 'bank', 'method_name' => 'x', 'details' => ['account_name' => 'a', 'account_number' => '1'], 'otp_code' => '000000',
        ])->assertUnprocessable()->assertJsonPath('code', 'OTP_EXPIRED'); // no code was issued
        $this->code();
        $this->bearer($this->marketer)->postJson('/api/v1/payout-accounts', [
            'method_type' => 'bank', 'method_name' => 'x', 'details' => ['account_name' => 'a', 'account_number' => '1'], 'otp_code' => '000000',
        ])->assertUnprocessable()->assertJsonPath('code', 'OTP_INVALID');

        $this->add()->assertCreated()
            ->assertJsonPath('data.account_number_masked', '••••••4567')
            ->assertJsonPath('data.is_default', true)
            ->assertJsonMissingPath('data.account_number');

        $raw = (string) DB::table('reseller_payout_accounts')->value('account_details_encrypted');
        $this->assertStringNotContainsString('3001234567', $raw);
        $this->assertStringNotContainsString('علي', $raw);
        $this->assertSame('3001234567', ResellerPayoutAccount::query()->firstOrFail()->account_details_encrypted['account_number']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payout_accounts.added']);
        $this->assertStringNotContainsString('3001234567', (string) DB::table('audit_logs')->where('action', 'payout_accounts.added')->value('new_values'));

        $this->add(['details' => ['account_name' => 'a']])->assertUnprocessable()->assertJsonValidationErrors('details.account_number');
        $this->add(['method_type' => 'crypto'])->assertUnprocessable()->assertJsonValidationErrors('method_type');
    }

    public function test_changing_details_creates_a_new_account_and_keeps_the_old_one_for_history(): void
    {
        $old = (int) $this->add()->json('data.id');

        $new = $this->bearer($this->marketer)->patchJson("/api/v1/payout-accounts/{$old}", [
            'details' => ['account_name' => 'علي أحمد', 'account_number' => '3009998888'], 'otp_code' => $this->code(),
        ])->assertOk()->assertJsonPath('data.account_number_masked', '••••••8888')->assertJsonPath('data.is_default', true)->json('data.id');

        $this->assertNotSame($old, $new);
        $this->assertFalse(ResellerPayoutAccount::query()->findOrFail($old)->is_active);
        $this->assertSame('3001234567', ResellerPayoutAccount::query()->findOrFail($old)->account_details_encrypted['account_number']);
        $this->bearer($this->marketer)->getJson('/api/v1/payout-accounts')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $new);
        $this->bearer($this->marketer)->patchJson("/api/v1/payout-accounts/{$old}", ['is_default' => true, 'otp_code' => $this->code()])->assertConflict();

        // Without an OTP, nothing changes.
        $this->bearer($this->marketer)->patchJson("/api/v1/payout-accounts/{$new}", ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('otp_code');
        $this->bearer($this->marketer)->patchJson("/api/v1/payout-accounts/{$new}", ['is_active' => false, 'otp_code' => $this->code()])->assertOk()->assertJsonPath('data.is_active', false);
        $this->bearer($this->marketer)->getJson('/api/v1/payout-accounts')->assertJsonCount(0, 'data');
    }

    public function test_one_default_account_and_others_accounts_are_hidden(): void
    {
        $first = (int) $this->add()->json('data.id');
        $second = (int) $this->add(['method_type' => 'e_wallet', 'method_name' => 'جوالي', 'details' => ['account_name' => 'علي', 'account_number' => '777123456'], 'is_default' => true])->json('data.id');
        $this->assertFalse(ResellerPayoutAccount::query()->findOrFail($first)->is_default);
        $this->assertTrue(ResellerPayoutAccount::query()->findOrFail($second)->is_default);

        $other = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $other->id, 'status' => ResellerApplicationStatus::Approved]);
        ResellerProfile::factory()->create(['user_id' => $other->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->bearer($other)->getJson('/api/v1/payout-accounts')->assertJsonCount(0, 'data');
        $this->bearer($other)->patchJson("/api/v1/payout-accounts/{$first}", ['is_active' => false, 'otp_code' => '123456'])->assertNotFound();
        $this->bearer($this->customer)->getJson('/api/v1/payout-accounts')->assertForbidden();
    }

    public function test_finance_manages_versioned_fee_rules(): void
    {
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $post = fn (array $body) => $this->postJson('/api/v1/admin/payout-fee-rules', $body, self::ORIGIN);

        $post(['method_type' => 'bank', 'currency' => 'YER', 'fee_type' => 'fixed', 'fee_value' => '500', 'min_amount' => '5000'])->assertCreated();
        $this->travel(1)->seconds();
        $post(['method_type' => 'bank', 'currency' => 'YER', 'fee_type' => 'percentage', 'fee_value' => '1.5'])->assertCreated();
        $post(['method_type' => 'bank', 'currency' => 'YER', 'fee_type' => 'percentage', 'fee_value' => '101'])->assertUnprocessable()->assertJsonValidationErrors('fee_value');
        $post(['method_type' => 'bank', 'currency' => 'YER', 'fee_type' => 'fixed', 'fee_value' => '10.5'])->assertUnprocessable()->assertJsonValidationErrors('fee_value');
        $post(['method_type' => 'bank', 'currency' => 'YER', 'fee_type' => 'fixed', 'fee_value' => '5', 'starts_at' => now()->subDay()->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('starts_at');

        $rules = $this->getJson('/api/v1/admin/payout-fee-rules', self::ORIGIN)->assertOk()->json('data');
        $this->assertCount(2, $rules);
        $this->assertSame(['percentage', true], [$rules[0]['fee_type'], $rules[0]['in_force']]);
        $this->assertFalse($rules[1]['in_force']); // the older version stays in the history
        $this->assertDatabaseHas('audit_logs', ['action' => 'payout_fee_rules.created']);

        $conv = fn (array $body) => $this->postJson('/api/v1/admin/currency-conversion-fee-rules', $body, self::ORIGIN);
        $conv(['from_currency' => 'YER', 'to_currency' => 'SAR', 'fee_type' => 'percentage', 'fee_value' => '2'])->assertCreated();
        $conv(['from_currency' => 'YER', 'to_currency' => 'YER', 'fee_type' => 'fixed', 'fee_value' => '1'])->assertUnprocessable()->assertJsonValidationErrors('to_currency');
        $this->getJson('/api/v1/admin/currency-conversion-fee-rules', self::ORIGIN)->assertJsonPath('data.0.in_force', true);

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->getJson('/api/v1/admin/payout-fee-rules', self::ORIGIN)->assertForbidden();
    }
}
