<?php

namespace Tests\Feature\Payouts;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Models\Commission;

/** P17 batch 4: transfer, proof and confirmation, or failure (prompt test 17; D-15, D-123, D-124). */
class PayoutPaymentTest extends PayoutTestCase
{
    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        $this->finance = $this->userWithRoles(['finance_staff']);
        $this->earn();
        $this->feeRule();
    }

    private function approved(string $type = 'partial', ?string $amount = '900', ?User $approver = null): string
    {
        $id = (string) $this->requestPayout(array_filter(['request_type' => $type, 'amount' => $amount]))->assertCreated()->json('data.id');
        $this->actingAsStaff($approver ?? $this->finance);
        $this->postJson("/api/v1/admin/payouts/{$id}/approve", [], self::ORIGIN)->assertOk();

        return $id;
    }

    /** @param  array<string, mixed>|null  $body */
    private function markPaid(string $id, ?array $body = null, ?User $as = null): TestResponse
    {
        $this->actingAsStaff($as ?? $this->finance);

        return $this->post("/api/v1/admin/payouts/{$id}/mark-paid", $body ?? ['reference_number' => 'TRX-'.random_int(1000, 9999), 'proof' => UploadedFile::fake()->image('t.png')],
            self::ORIGIN + ['Accept' => 'application/json']);
    }

    private function commission(int $productId): Commission
    {
        return Commission::query()->whereIn('order_item_id', DB::table('order_items')->where('product_id', $productId)->pluck('id'))->firstOrFail();
    }

    public function test_prompt_17_confirmation_records_payout_paid_and_pays_the_allocated_commissions(): void
    {
        $id = $this->approved();
        $this->markPaid($id)->assertOk()->assertJsonPath('data.status', 'paid');

        $this->assertSame(['available' => '400.00', 'reserved' => '0.00'], array_intersect_key($this->wallet(), ['available' => 1, 'reserved' => 1]));
        $this->assertDatabaseHas('reseller_wallet_transactions', ['entry_type' => 'payout_paid', 'amount' => 900, 'from_bucket' => 'reserved']);
        $this->assertSame(['paid', 'paid'], DB::table('payout_request_items')->orderBy('id')->pluck('status')->all());
        $this->assertDatabaseHas('payout_payments', ['paid_by' => $this->finance->id, 'paid_amount' => 800]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payouts.paid']);

        // pot (600) fully paid → Paid; pan 300 of 700 → still Available (D-15)
        $pot = $this->commission($this->pot->id);
        $pan = $this->commission($this->pan->id);
        $this->assertSame([CommissionStatus::Paid, '600.00'], [$pot->status, (string) $pot->paid_amount]);
        $this->assertSame([CommissionStatus::Available, '300.00'], [$pan->status, (string) $pan->paid_amount]);

        // The second payout completes pan.
        $second = $this->approved('partial', '400');
        $this->markPaid($second)->assertOk();
        $pan->refresh();
        $this->assertSame([CommissionStatus::Paid, '700.00'], [$pan->status, (string) $pan->paid_amount]);
        $this->assertSame(['available' => '0.00', 'reserved' => '0.00'], array_intersect_key($this->wallet(), ['available' => 1, 'reserved' => 1]));
    }

    public function test_full_payout_pays_every_commission_and_empties_the_balance(): void
    {
        $id = $this->approved('full', null);
        $this->markPaid($id)->assertOk();

        $this->assertSame([CommissionStatus::Paid, CommissionStatus::Paid], Commission::query()->orderBy('id')->get()->map(fn (Commission $c) => $c->status)->all());
        $this->assertSame('0.00', $this->wallet()['available']);
        $this->assertSame(['pending', 'approved', 'available', 'paid'], DB::table('commission_status_history')->where('commission_id', $this->commission($this->pot->id)->id)->orderBy('id')->pluck('to_status')->all());
    }

    public function test_d123_reference_and_proof_are_both_required_and_paid_only_once(): void
    {
        $processing = (string) $this->requestPayout(['request_type' => 'partial', 'amount' => '200'])->assertCreated()->json('data.id');
        $this->markPaid($processing)->assertConflict(); // not approved yet

        $id = $this->approved('partial', '500');
        $this->markPaid($id, ['proof' => UploadedFile::fake()->image('t.png')])->assertUnprocessable()->assertJsonValidationErrors('reference_number');
        $this->markPaid($id, ['reference_number' => 'TRX-1'])->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->markPaid($id, ['reference_number' => 'TRX-1', 'proof' => UploadedFile::fake()->createWithContent('t.png', 'not an image')])->assertUnprocessable();
        $this->assertSame('700.00', $this->wallet()['reserved']); // 200 processing + 500 approved

        $this->markPaid($id)->assertOk();
        $this->markPaid($id)->assertConflict();
        $this->assertSame(1, DB::table('reseller_wallet_transactions')->where('entry_type', 'payout_paid')->count());

        $this->getJson("/api/v1/admin/payouts/{$id}/proof", self::ORIGIN)->assertOk()->assertJsonPath('data.mime_type', 'image/png');
        $this->assertDatabaseHas('audit_logs', ['action' => 'payouts.proof_viewed']);
    }

    public function test_d15_a_failed_transfer_gives_back_exactly_the_held_amount(): void
    {
        $id = $this->approved();
        $this->actingAsStaff($this->finance);
        $this->postJson("/api/v1/admin/payouts/{$id}/mark-failed", [], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/admin/payouts/{$id}/mark-failed", ['reason' => 'رقم الحساب مرفوض من البنك'], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure_reason', 'رقم الحساب مرفوض من البنك');

        $this->assertSame(['available' => '1300.00', 'reserved' => '0.00'], array_intersect_key($this->wallet(), ['available' => 1, 'reserved' => 1]));
        $this->assertSame(['released', 'released'], DB::table('payout_request_items')->orderBy('id')->pluck('status')->all());
        $this->assertSame(['0.00', '0.00'], Commission::query()->orderBy('id')->pluck('paid_amount')->map(fn ($a) => (string) $a)->all());
        $this->assertSame(0, DB::table('reseller_wallet_transactions')->where('entry_type', 'payout_paid')->count());
        $this->markPaid($id)->assertConflict();
    }

    public function test_d124_four_eyes_when_enabled(): void
    {
        $sameOff = $this->approved('partial', '300');
        $this->markPaid($sameOff)->assertOk(); // off by default: the same person may confirm

        DB::table('store_settings')->where('setting_key', 'payouts.four_eyes')->update(['value' => json_encode(true)]);
        $id = $this->approved('partial', '300');
        $this->markPaid($id)->assertForbidden();
        $this->markPaid($id, as: $this->userWithRoles(['finance_staff']))->assertOk();
    }

    public function test_only_finance_pays(): void
    {
        $id = $this->approved();
        foreach (['warehouse_staff', 'orders_officer', 'store_admin'] as $role) {
            $this->markPaid($id, as: $this->userWithRoles([$role]))->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->marketer)->post("/api/v1/admin/payouts/{$id}/mark-paid", ['reference_number' => 'x'], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame('900.00', $this->wallet()['reserved']);
    }
}
