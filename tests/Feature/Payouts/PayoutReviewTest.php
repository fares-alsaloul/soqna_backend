<?php

namespace Tests\Feature\Payouts;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Services\PermissionService;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Models\Commission;
use Modules\Payouts\Models\PayoutRequest;

/** P17 batch 3: approval, rejection and cancellation (steps 4 and 5; D-15, D-122, BR-010). */
class PayoutReviewTest extends PayoutTestCase
{
    private function payout(string $amount = '900'): string
    {
        $this->earn();
        $this->feeRule();

        return (string) $this->requestPayout(['request_type' => 'partial', 'amount' => $amount])->assertCreated()->json('data.id');
    }

    private function asFinance(): void
    {
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
    }

    public function test_approval_alone_pays_nothing_and_changes_no_commission(): void
    {
        $id = $this->payout();
        $this->asFinance();

        $this->postJson("/api/v1/admin/payouts/{$id}/approve", [], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame(['available' => '400.00', 'reserved' => '900.00'], array_intersect_key($this->wallet(), ['available' => 1, 'reserved' => 1]));
        $this->assertSame(0, DB::table('reseller_wallet_transactions')->where('entry_type', 'payout_paid')->count());
        $this->assertSame([CommissionStatus::Available, CommissionStatus::Available], Commission::query()->orderBy('id')->get()->map(fn (Commission $c) => $c->status)->all());
        $this->assertSame(['0.00', '0.00'], Commission::query()->orderBy('id')->pluck('paid_amount')->map(fn ($a) => (string) $a)->all());
        $this->assertNotNull(PayoutRequest::query()->value('reviewed_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'payouts.approved']);

        $this->postJson("/api/v1/admin/payouts/{$id}/approve", [], self::ORIGIN)->assertConflict()->assertJsonPath('code', 'PAYOUT_NOT_APPROVABLE');
        $this->postJson("/api/v1/admin/payouts/{$id}/reject", ['reason' => 'x'], self::ORIGIN)->assertConflict();
    }

    public function test_rejection_gives_back_exactly_the_held_amount_and_frees_the_commissions(): void
    {
        $id = $this->payout();
        $this->asFinance();

        $this->postJson("/api/v1/admin/payouts/{$id}/reject", [], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/admin/payouts/{$id}/reject", ['reason' => 'الحساب غير مطابق'], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_reason', 'الحساب غير مطابق');

        $this->assertSame(['available' => '1300.00', 'reserved' => '0.00'], array_intersect_key($this->wallet(), ['available' => 1, 'reserved' => 1]));
        $this->assertSame(['released', 'released'], DB::table('payout_request_items')->orderBy('id')->pluck('status')->all());
        $this->assertDatabaseHas('reseller_wallet_transactions', ['entry_type' => 'payout_released', 'amount' => 900]);

        // The freed commissions can be withdrawn again in full.
        $this->requestPayout(['request_type' => 'full'])->assertCreated()->assertJsonPath('data.gross_amount.amount', '1300.00');
    }

    public function test_d122_the_marketer_cancels_before_the_review_only(): void
    {
        $id = $this->payout();

        $this->bearer($this->marketer)->postJson("/api/v1/payouts/{$id}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_reason', 'cancelled_by_reseller');
        $this->assertSame('1300.00', $this->wallet()['available']);
        $this->bearer($this->marketer)->postJson("/api/v1/payouts/{$id}/cancel")->assertConflict();

        $second = (string) $this->requestPayout(['request_type' => 'partial', 'amount' => '500'])->json('data.id');
        $this->asFinance();
        $this->postJson("/api/v1/admin/payouts/{$second}/approve", [], self::ORIGIN)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->bearer($this->marketer)->postJson("/api/v1/payouts/{$second}/cancel")->assertConflict(); // reviewed already
        $this->assertDatabaseHas('audit_logs', ['action' => 'payouts.cancelled_by_reseller']);
    }

    public function test_only_finance_reviews_and_never_their_own_payout(): void
    {
        $id = $this->payout();

        // The marketer has no review route, even claiming a permission.
        $this->bearer($this->marketer)->postJson("/api/v1/admin/payouts/{$id}/approve", ['permission' => 'payouts.approve'], ['X-Permission' => 'payouts.approve'])->assertForbidden();
        foreach (['warehouse_staff', 'orders_officer', 'customer_service', 'store_admin'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->postJson("/api/v1/admin/payouts/{$id}/approve", [], self::ORIGIN)->assertForbidden();
        }
        $this->assertSame('processing', PayoutRequest::query()->value('status')?->value);

        // A finance employee who is also this marketer cannot approve the payout (BR-010).
        $this->marketer->roles()->attach(DB::table('roles')->where('code', 'finance_staff')->value('id'));
        app(PermissionService::class)->flush();
        $this->actingAsStaff($this->marketer);
        $this->postJson("/api/v1/admin/payouts/{$id}/approve", [], self::ORIGIN)->assertForbidden();
    }

    public function test_admin_sees_the_queue_and_the_account_to_pay_with_an_audit(): void
    {
        $id = $this->payout();
        $this->asFinance();

        $this->getJson('/api/v1/admin/payouts?status=processing', self::ORIGIN)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reseller.id', $this->marketer->public_id);
        $this->getJson("/api/v1/admin/payouts?reseller_id={$this->customer->public_id}", self::ORIGIN)->assertJsonCount(0, 'data');

        $this->getJson("/api/v1/admin/payouts/{$id}", self::ORIGIN)->assertOk()
            ->assertJsonPath('data.payout_account.details.account_number', '3001234567')
            ->assertJsonCount(2, 'data.items');
        $this->assertDatabaseHas('audit_logs', ['action' => 'payouts.account_viewed']);

        // The marketer's own view never shows the full account.
        $this->app['auth']->forgetGuards();
        $this->assertStringNotContainsString('3001234567', (string) $this->bearer($this->marketer)->getJson("/api/v1/payouts/{$id}")->getContent());
    }
}
