<?php

namespace Tests\Feature\Commissions;

use App\Support\Api\ApiException;
use Illuminate\Support\Facades\DB;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Models\Commission;
use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType;
use Modules\Wallet\Services\LedgerService;

/** P16 batch 3: returns, late refunds, holds, disputes and availability (prompt tests 13 and 14; D-14, D-56, D-116 to D-118). */
class CommissionReturnsAndAvailabilityTest extends CommissionTestCase
{
    private function item(Order $order, int $productId): int
    {
        return (int) DB::table('order_items')->where('order_id', $order->id)->where('product_id', $productId)->value('id');
    }

    private function commissionOf(Order $order, int $productId): Commission
    {
        return Commission::query()->where('order_item_id', $this->item($order, $productId))->firstOrFail();
    }

    /** Opens a return; with $receive it is approved and received (the commission is reversed then). */
    private function returnOf(Order $order, int $productId, int $quantity, bool $receive = true): string
    {
        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $id = (string) $this->postJson('/api/v1/admin/returns', ['order_id' => $order->public_id, 'reason_type' => 'defect',
            'items' => [['item_id' => $this->item($order, $productId), 'quantity' => $quantity]]], self::ORIGIN)->assertCreated()->json('data.id');
        if ($receive) {
            $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'approve'], self::ORIGIN)->assertOk();
            $this->postJson("/api/v1/admin/returns/{$id}/receive", [], self::ORIGIN)->assertOk();
        }
        $this->app['auth']->forgetGuards();

        return $id;
    }

    private function closeWindows(): void
    {
        $this->artisan('returns:close-windows')->assertSuccessful();
    }

    public function test_prompt_13_partial_return_reverses_only_its_quantity_and_a_full_return_reverses_the_line(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 2, $this->pan->id => 1]));
        $this->assertSame('1300.00', $this->wallet()['approved']);

        $this->returnOf($order, $this->pot->id, 1);
        $pot = $this->commissionOf($order, $this->pot->id);
        $this->assertSame([CommissionStatus::Approved, 1, '300.00', '300.00'], [$pot->status, $pot->returned_quantity, (string) $pot->reversed_amount, (string) $pot->net_amount]);
        $this->assertSame('1000.00', $this->wallet()['approved']); // net 1,000

        $this->returnOf($order, $this->pan->id, 1);
        $pan = $this->commissionOf($order, $this->pan->id);
        $this->assertSame([CommissionStatus::Reversed, '0.00', '700.00'], [$pan->status, (string) $pan->net_amount, (string) $pan->reversed_amount]);
        $this->assertSame('300.00', $this->wallet()['approved']);
        $this->assertSame(['pending', 'approved', 'reversed'], DB::table('commission_status_history')->where('commission_id', $pan->id)->orderBy('id')->pluck('to_status')->all());
    }

    public function test_prompt_14_available_after_the_window_once_and_automatically(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 2, $this->pan->id => 1]));

        $this->travel(6)->days();
        $this->closeWindows();
        $this->assertSame('1300.00', $this->wallet()['approved']);

        $this->travel(2)->days();
        $this->closeWindows();
        $this->assertSame(['approved' => '0.00', 'available' => '1300.00'], array_intersect_key($this->wallet(), ['approved' => 1, 'available' => 1]));
        $this->assertSame(CommissionStatus::Available, $this->commissionOf($order, $this->pot->id)->status);

        $this->closeWindows();
        $this->artisan('commissions:make-available')->expectsOutput('Commissions made available: 0');
        $this->assertSame(2, DB::table('reseller_wallet_transactions')->where('entry_type', 'commission_made_available')->count(), 'once');
    }

    public function test_an_open_return_keeps_the_commission_approved_until_it_closes(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 2]));
        $id = $this->returnOf($order, $this->pot->id, 1, receive: false);

        $this->travel(8)->days();
        $this->closeWindows();
        $this->assertSame(CommissionStatus::Approved, $this->commissionOf($order, $this->pot->id)->status);

        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'reject', 'reason' => 'خارج الشروط'], self::ORIGIN)->assertOk();
        $this->closeWindows();
        $this->assertSame(CommissionStatus::Available, $this->commissionOf($order, $this->pot->id)->status);
        $this->assertSame('600.00', $this->wallet()['available']);
    }

    public function test_a_complaint_dispute_holds_the_commission_and_the_sweep_releases_it_when_closed(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1]));
        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $dispute = $this->postJson('/api/v1/admin/disputes', ['order_id' => $order->public_id, 'type' => 'complaint', 'notes' => 'شكوى'], self::ORIGIN)->json('data.id');
        $this->app['auth']->forgetGuards();

        $this->travel(8)->days();
        $this->closeWindows(); // the window closes (no return), but the dispute holds the commission
        $this->assertSame(CommissionStatus::Approved, $this->commissionOf($order, $this->pot->id)->status);

        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $this->postJson("/api/v1/admin/disputes/{$dispute}/close", ['resolution' => 'حُلّت'], self::ORIGIN)->assertOk();
        $this->artisan('commissions:make-available')->expectsOutput('Commissions made available: 1');
        $this->assertSame(CommissionStatus::Available, $this->commissionOf($order, $this->pot->id)->status);
    }

    public function test_a_held_commission_waits_for_finance_and_continue_or_reject_decide(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1, $this->pan->id => 1]));
        $machine = app(CommissionStateMachine::class);
        $machine->hold($this->commissionOf($order, $this->pot->id), 'تطابق مشبوه', $this->admin);
        $machine->hold($this->commissionOf($order, $this->pan->id), 'تطابق مشبوه', $this->admin);

        $this->travel(8)->days();
        $this->closeWindows();
        $this->assertSame(CommissionStatus::Approved, $this->commissionOf($order, $this->pot->id)->status);

        $machine->decideHold($this->commissionOf($order, $this->pot->id), true, 'تحقق سليم', $this->admin);
        $this->assertSame(CommissionStatus::Available, $this->commissionOf($order, $this->pot->id)->status);

        $machine->decideHold($this->commissionOf($order, $this->pan->id), false, 'احتيال', $this->admin);
        $this->assertSame(CommissionStatus::Cancelled, $this->commissionOf($order, $this->pan->id)->status);
        $this->assertSame(['approved' => '0.00', 'available' => '300.00'], array_intersect_key($this->wallet(), ['approved' => 1, 'available' => 1]));
        $this->assertDatabaseHas('audit_logs', ['action' => 'commissions.hold_rejected']);

        $this->expectException(ApiException::class);
        $machine->decideHold($this->commissionOf($order, $this->pot->id), true, 'again', $this->admin); // not held any more
    }

    public function test_d117_late_reversal_takes_the_available_balance_below_zero_and_review_rejects_reverse(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 2, $this->pan->id => 1]));
        $this->travel(8)->days();
        $this->closeWindows();
        $this->assertSame('1300.00', $this->wallet()['available']);

        // A late return on an available line is reversed from the available balance (D-56).
        app(CommissionStateMachine::class)->reverseForReturn(OrderItem::query()->findOrFail($this->item($order, $this->pan->id)), 1, 999001);
        $this->assertSame('600.00', $this->wallet()['available']);
        $this->assertSame(CommissionStatus::Reversed, $this->commissionOf($order, $this->pan->id)->status);
        app(CommissionStateMachine::class)->reverseForReturn(OrderItem::query()->findOrFail($this->item($order, $this->pan->id)), 1, 999001); // once
        $this->assertSame('600.00', $this->wallet()['available']);

        // Review rejects the remaining available commission: reversed, and the balance can go negative (D-56).
        app(LedgerService::class)->post($this->profile->id, 'YER', ResellerWalletTransactionEntryType::Adjustment, 'available', null, '500', 'adj-test', ['note' => 'test']);
        $pot = app(CommissionStateMachine::class)->hold($this->commissionOf($order, $this->pot->id), 'استرداد متأخر', $this->admin);
        app(CommissionStateMachine::class)->decideHold($pot, false, 'عكس', $this->admin);
        $this->assertSame(CommissionStatus::Reversed, $this->commissionOf($order, $this->pot->id)->status);
        $this->assertSame('-500.00', $this->wallet()['available']);
    }

    public function test_d117_a_refund_by_decision_holds_the_orders_commissions(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1]));
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $refund = $this->postJson('/api/v1/admin/refunds', ['order_id' => $order->public_id, 'amount' => '1000', 'notes' => 'تعويض'], self::ORIGIN + ['Idempotency-Key' => 'goodwill-000000001'])->json('data.id');
        $this->post("/api/v1/admin/refunds/{$refund}/complete", ['reference_number' => 'C-1'], self::ORIGIN + ['Accept' => 'application/json'])->assertOk();

        $commission = $this->commissionOf($order, $this->pot->id);
        $this->assertTrue($commission->review_hold);
        $this->assertSame(CommissionStatus::Approved, $commission->status, 'not reversed automatically');

        $this->travel(8)->days();
        $this->closeWindows();
        $this->assertSame(CommissionStatus::Approved, $this->commissionOf($order, $this->pot->id)->status);
    }
}
