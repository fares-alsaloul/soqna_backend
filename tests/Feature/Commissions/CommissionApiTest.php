<?php

namespace Tests\Feature\Commissions;

use Illuminate\Support\Facades\DB;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Models\Commission;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Models\ResellerWallet;

/** P16 batch 4: marketer and admin APIs (own data only, no customer data, D-16, D-35, D-115 to D-119). */
class CommissionApiTest extends CommissionTestCase
{
    public function test_marketer_sees_own_commissions_without_customer_data(): void
    {
        $this->customer->forceFill(['name' => 'العميلة هدى', 'phone' => '+967771234000'])->save();
        $order = $this->collect($this->order([$this->pot->id => 2, $this->pan->id => 1]));

        $response = $this->bearer($this->marketer)->getJson('/api/v1/commissions')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.product_name', 'pot')
            ->assertJsonPath('data.1.unit_amount', ['amount' => '300.00', 'currency' => 'YER'])
            ->assertJsonPath('data.1.net_amount', ['amount' => '600.00', 'currency' => 'YER'])
            ->assertJsonPath('data.1.status', 'approved');
        $body = (string) $response->getContent();
        foreach (['هدى', '+967771234000', $this->customer->public_id, $order->public_id, 'review_hold_reason', 'reseller'] as $private) {
            $this->assertStringNotContainsString($private, $body, "exposes {$private}");
        }

        $id = $response->json('data.0.id');
        $this->bearer($this->marketer)->getJson("/api/v1/commissions/{$id}")->assertOk()
            ->assertJsonPath('data.history.*.to', ['pending', 'approved'])
            ->assertJsonMissingPath('data.history.0.actor_id');
        $this->bearer($this->marketer)->getJson('/api/v1/commissions?status=pending')->assertJsonCount(0, 'data');
    }

    public function test_prompt_18_wallets_per_currency_and_their_ledger(): void
    {
        $this->collect($this->order([$this->pot->id => 1]));
        $this->collect($this->order([$this->pot->id => 1], currency: 'SAR', buyer: $this->customer(['preferred_currency' => 'SAR'])));

        $wallets = $this->bearer($this->marketer)->getJson('/api/v1/wallets')->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->assertSame(['SAR', 'YER'], array_column($wallets, 'currency'));
        $this->assertSame(['amount' => '300.00', 'currency' => 'YER'], $wallets[1]['approved']);
        $this->assertArrayNotHasKey('total', $wallets[0]); // never a sum across currencies

        $this->bearer($this->marketer)->getJson('/api/v1/wallets/YER/transactions')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.type', 'commission_approved')->assertJsonMissingPath('data.0.created_by');
        $this->bearer($this->marketer)->getJson('/api/v1/wallets/USD/transactions')->assertNotFound();
    }

    public function test_marketers_see_nothing_of_each_other_and_cannot_act(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1]));
        $commission = Commission::query()->firstOrFail();

        $other = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $other->id, 'status' => ResellerApplicationStatus::Approved]);
        ResellerProfile::factory()->create(['user_id' => $other->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);

        $this->bearer($other)->getJson('/api/v1/commissions')->assertOk()->assertJsonCount(0, 'data');
        $this->bearer($other)->getJson("/api/v1/commissions/{$commission->public_id}")->assertNotFound();
        $this->bearer($other)->getJson('/api/v1/wallets')->assertJsonCount(0, 'data');
        $this->bearer($this->customer)->getJson('/api/v1/commissions')->assertForbidden()->assertJsonPath('code', 'RESELLER_NOT_ELIGIBLE');

        // The marketer cannot change a commission: there is no app route, and admin routes are refused.
        $this->bearer($this->marketer)->postJson("/api/v1/admin/commissions/{$commission->public_id}/release-hold", ['decision' => 'continue', 'reason' => 'x'])->assertForbidden();
        $this->bearer($this->marketer)->getJson('/api/v1/admin/wallets')->assertForbidden();
        $this->assertNotNull($order);
    }

    public function test_finance_only_and_warehouse_staff_reach_no_financial_api(): void
    {
        $this->collect($this->order([$this->pot->id => 1]));
        $commission = Commission::query()->firstOrFail();

        foreach (['warehouse_staff', 'orders_officer', 'customer_service', 'products_manager'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->getJson('/api/v1/admin/commissions', self::ORIGIN)->assertForbidden();
            $this->getJson('/api/v1/admin/wallets', self::ORIGIN)->assertForbidden();
            $this->postJson("/api/v1/admin/commissions/{$commission->public_id}/review-hold", ['reason' => 'x'], self::ORIGIN)->assertForbidden();
        }
    }

    public function test_admin_lists_filters_and_reads_commissions(): void
    {
        $this->collect($this->order([$this->pot->id => 2, $this->pan->id => 1]));
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));

        $this->getJson("/api/v1/admin/commissions?reseller_id={$this->marketer->public_id}", self::ORIGIN)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/admin/commissions?product_id={$this->pan->public_id}", self::ORIGIN)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.gross_amount', ['amount' => '700.00', 'currency' => 'YER'])
            ->assertJsonPath('data.0.reseller.id', $this->marketer->public_id)
            ->assertJsonPath('data.0.link_code', $this->links[$this->pan->id]->short_code);
        $this->getJson('/api/v1/admin/commissions?status=available', self::ORIGIN)->assertJsonCount(0, 'data');

        $id = Commission::query()->value('public_id');
        $this->getJson("/api/v1/admin/commissions/{$id}", self::ORIGIN)->assertOk()->assertJsonPath('data.history.0.to', 'pending');
        $this->getJson("/api/v1/admin/wallets?reseller_id={$this->marketer->public_id}", self::ORIGIN)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.approved', ['amount' => '1300.00', 'currency' => 'YER']);
    }

    public function test_review_hold_and_release_through_the_api(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1]));
        $id = (string) Commission::query()->value('public_id');
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));

        $this->postJson("/api/v1/admin/commissions/{$id}/review-hold", [], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/admin/commissions/{$id}/review-hold", ['reason' => 'نقرات مكثفة'], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.under_review', true)->assertJsonPath('data.review_hold_reason', 'نقرات مكثفة');
        $this->postJson("/api/v1/admin/commissions/{$id}/review-hold", ['reason' => 'x'], self::ORIGIN)->assertConflict();
        $this->getJson('/api/v1/admin/commissions?under_review=1', self::ORIGIN)->assertJsonCount(1, 'data');

        $this->travel(8)->days();
        $this->artisan('returns:close-windows');
        $this->assertSame(CommissionStatus::Approved, Commission::query()->value('status'));

        $this->postJson("/api/v1/admin/commissions/{$id}/release-hold", ['decision' => 'continue'], self::ORIGIN)->assertUnprocessable();
        $this->postJson("/api/v1/admin/commissions/{$id}/release-hold", ['decision' => 'continue', 'reason' => 'سليم'], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.status', 'available')->assertJsonPath('data.under_review', false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'commissions.hold_released']);
        $this->assertNotNull($order);
    }

    public function test_d119_adjustments_on_the_available_balance(): void
    {
        $this->collect($this->order([$this->pot->id => 1]));
        $wallet = ResellerWallet::query()->firstOrFail();
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $post = fn (array $body, string $key = 'adjust-key-0000001') => $this->postJson("/api/v1/admin/wallets/{$wallet->id}/adjustments", $body, self::ORIGIN + ['Idempotency-Key' => $key]);

        $first = $post(['direction' => 'credit', 'amount' => '150', 'reason' => 'تعويض خطأ'])->assertCreated()
            ->assertJsonPath('data.wallet.available', ['amount' => '150.00', 'currency' => 'YER'])->json('data.entry.id');
        $this->assertSame($first, $post(['direction' => 'credit', 'amount' => '150', 'reason' => 'تعويض خطأ'])->assertCreated()->json('data.entry.id'));
        $post(['direction' => 'credit', 'amount' => '200', 'reason' => 'x'])->assertConflict()->assertJsonPath('code', 'DUPLICATE_REQUEST');
        $post(['direction' => 'debit', 'amount' => '500', 'reason' => 'x'], 'adjust-key-0000002')->assertUnprocessable()->assertJsonPath('code', 'INSUFFICIENT_AVAILABLE_BALANCE');
        $post(['direction' => 'debit', 'amount' => '10.5', 'reason' => 'x'], 'adjust-key-0000003')->assertUnprocessable()->assertJsonValidationErrors('amount');
        $post(['direction' => 'credit', 'amount' => '10'], 'adjust-key-0000004')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $post(['direction' => 'debit', 'amount' => '50', 'reason' => 'تصحيح'], 'adjust-key-0000005')->assertCreated()
            ->assertJsonPath('data.wallet.available', ['amount' => '100.00', 'currency' => 'YER']);

        $this->assertSame(2, DB::table('reseller_wallet_transactions')->where('entry_type', 'adjustment')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'wallets.adjusted']);
        $this->getJson("/api/v1/admin/wallets/{$wallet->id}/transactions", self::ORIGIN)->assertOk()->assertJsonPath('data.0.note', 'تصحيح');

        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $post(['direction' => 'credit', 'amount' => '1', 'reason' => 'x'], 'adjust-key-0000006')->assertForbidden();
    }
}
