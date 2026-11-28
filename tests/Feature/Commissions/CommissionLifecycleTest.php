<?php

namespace Tests\Feature\Commissions;

use App\Support\Api\ApiException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Models\Commission;
use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Payments\Events\OrderPaid;
use Modules\Payments\Models\Payment;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Services\CommissionRuleService;

/** P16 batch 2: creation, approval and cancellation (prompt tests 10, 11, 12, 18; D-13, D-113 to D-118). */
class CommissionLifecycleTest extends CommissionTestCase
{
    public function test_prompt_10_cod_creates_1300_and_approves_at_collection(): void
    {
        $order = $this->order([$this->pot->id => 2, $this->pan->id => 1]);
        $this->assertCount(0, $this->commissions($order), 'nothing before the money is confirmed (D-95)');

        $this->collect($order);

        $commissions = $this->commissions($order);
        $this->assertCount(2, $commissions);
        $this->assertSame(['600.00', '700.00'], $commissions->map(fn (Commission $c) => (string) $c->gross_amount)->all());
        $this->assertSame('1300.00', bcadd((string) $commissions[0]->net_amount, (string) $commissions[1]->net_amount, 2));
        $this->assertSame([2, '300.00', 'YER'], [$commissions[0]->quantity, (string) $commissions[0]->unit_amount, $commissions[0]->currency]);

        // COD: collection is delivery, so they are approved right away (BR-072), each step recorded once.
        $this->assertSame([CommissionStatus::Approved, CommissionStatus::Approved], $commissions->map(fn (Commission $c) => $c->status)->all());
        $this->assertSame([[null, 'pending'], ['pending', 'approved']],
            DB::table('commission_status_history')->where('commission_id', $commissions[0]->id)->orderBy('id')->get()->map(fn ($r) => [$r->from_status, $r->to_status])->all());
        $this->assertSame(['pending' => '0.00', 'approved' => '1300.00', 'available' => '0.00', 'reserved' => '0.00'], $this->wallet());
    }

    public function test_wallet_transfer_is_pending_at_verification_and_approved_at_delivery(): void
    {
        $order = $this->order([$this->pot->id => 2, $this->pan->id => 1], OrderPaymentMethod::WalletTransfer);
        $this->verifyTransfer($order);

        $this->assertSame([CommissionStatus::Pending, CommissionStatus::Pending], $this->commissions($order)->map(fn (Commission $c) => $c->status)->all());
        $this->assertSame('1300.00', $this->wallet()['pending']);

        $this->ship($order);
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $shipment = (int) DB::table('shipments')->where('order_id', $order->id)->value('id');
        $this->postJson("/api/v1/admin/shipments/{$shipment}/events", ['type' => 'delivered'], self::ORIGIN)->assertCreated();

        $this->assertSame([CommissionStatus::Approved, CommissionStatus::Approved], $this->commissions($order)->map(fn (Commission $c) => $c->status)->all());
        $this->assertSame(['pending' => '0.00', 'approved' => '1300.00'], array_intersect_key($this->wallet(), ['pending' => 1, 'approved' => 1]));
    }

    public function test_prompt_11_a_repeated_payment_event_creates_nothing_and_the_unique_key_holds(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 2]));
        $this->assertCount(1, $this->commissions($order));

        OrderPaid::dispatch($order, Payment::query()->where('order_id', $order->id)->firstOrFail());
        app(CommissionStateMachine::class)->createForOrder($order);
        $this->assertCount(1, $this->commissions($order));
        $this->assertSame('600.00', $this->wallet()['approved']);
        $this->assertSame(2, DB::table('reseller_wallet_transactions')->count()); // created + approved, once each

        $this->expectException(QueryException::class);
        $existing = $this->commissions($order)->first();
        DB::table('commissions')->insert(array_merge((array) DB::table('commissions')->where('id', $existing?->id)->first(), ['id' => null, 'public_id' => strtoupper(substr(md5('x'), 0, 26))]));
    }

    public function test_prompt_12_cancelling_cancels_commissions_and_empties_the_pending_balance(): void
    {
        $order = $this->order([$this->pot->id => 2, $this->pan->id => 1], OrderPaymentMethod::WalletTransfer);
        $this->verifyTransfer($order);
        $this->assertSame('1300.00', $this->wallet()['pending']);

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cancel", ['reason' => 'نفاد'], self::ORIGIN)->assertOk();

        $this->assertSame([CommissionStatus::Cancelled, CommissionStatus::Cancelled], $this->commissions($order)->map(fn (Commission $c) => $c->status)->all());
        $this->assertSame('0.00', $this->wallet()['pending']);
        $this->assertSame(2, DB::table('reseller_wallet_transactions')->where('entry_type', 'commission_cancelled')->count());
        $this->assertNotNull($this->commissions($order)->first()?->cancelled_at);
    }

    public function test_prompt_18_two_currencies_go_to_two_wallets(): void
    {
        $this->collect($this->order([$this->pot->id => 1]));
        $sar = $this->collect($this->order([$this->pot->id => 1], currency: 'SAR', buyer: $this->customer(['preferred_currency' => 'SAR'])));

        $this->assertSame('SAR', $this->commissions($sar)->first()?->currency);
        $this->assertSame('300.00', $this->wallet('YER')['approved']);
        $this->assertSame('2.01', $this->wallet('SAR')['approved']); // 300 YER × 0.0067, frozen at the order (D-22)
        $this->assertSame(2, DB::table('reseller_wallets')->where('reseller_profile_id', $this->profile->id)->count());
    }

    public function test_d13_no_commission_on_the_marketers_own_purchase_even_with_an_injected_attribution(): void
    {
        $own = $this->order([$this->pot->id => 1], buyer: $this->marketer); // the checkout already refuses the attribution
        $this->assertNull(DB::table('order_items')->where('order_id', $own->id)->value('referral_attribution_id'));

        // Defensive: inject the attribution and the snapshot by hand, then pay.
        $other = $this->order([$this->pot->id => 1]); // a real attribution of the customer, reused
        $snapshot = DB::table('order_items')->where('order_id', $other->id)
            ->first(['referral_attribution_id', 'commission_type', 'commission_rule_id', 'commission_unit_amount', 'commission_base_amount', 'commission_amount_source']);
        DB::table('order_items')->where('order_id', $own->id)->update((array) $snapshot);
        $this->collect($own);

        $this->assertCount(0, $this->commissions($own));
        $this->assertDatabaseHas('audit_logs', ['action' => 'commissions.self_purchase_skipped']);
    }

    public function test_a_commission_rule_change_after_the_order_changes_nothing(): void
    {
        $order = $this->order([$this->pot->id => 2]);
        $this->actingAs($this->admin);
        app(CommissionRuleService::class)->createVersion($this->pot, Type::Fixed, '900', null, [], null, null, $this->admin);
        $this->app['auth']->forgetGuards();

        $this->collect($order);
        $this->assertSame('600.00', (string) $this->commissions($order)->first()?->gross_amount);
    }

    public function test_only_allowed_transitions(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1]));
        $commission = $this->commissions($order)->firstOrFail();
        $machine = app(CommissionStateMachine::class);

        foreach ([CommissionStatus::Pending, CommissionStatus::Paid] as $to) {
            try {
                $machine->transition($commission, $to, null, 'x');
                $this->fail("approved → {$to->value} accepted");
            } catch (ApiException $e) {
                $this->assertSame('CONFLICT_STATE', $e->errorCode);
            }
        }
        $machine->transition($commission, CommissionStatus::Cancelled, null, 'test');
        $this->expectException(ApiException::class);
        $machine->transition($commission->refresh(), CommissionStatus::Available, null, 'x'); // cancelled → available
    }

    public function test_review_hold_and_open_disputes_stop_the_approval(): void
    {
        $held = $this->order([$this->pot->id => 1], OrderPaymentMethod::WalletTransfer);
        $this->verifyTransfer($held);
        app(CommissionStateMachine::class)->hold($this->commissions($held)->firstOrFail(), 'نقرات غير طبيعية', $this->admin);

        $disputed = $this->order([$this->pan->id => 1], OrderPaymentMethod::WalletTransfer);
        $this->verifyTransfer($disputed);
        DB::table('disputes')->insert(['order_id' => $disputed->id, 'order_item_id' => null, 'dispute_type' => 'complaint', 'status' => 'open', 'notes' => 'x', 'opened_by' => $this->admin->id, 'opened_at' => now()]);

        foreach ([$held, $disputed] as $order) {
            $this->ship($order);
            app(OrderStateMachine::class)->transition($order, OrderStatus::Delivered, $this->admin);
        }

        $this->assertSame(CommissionStatus::Pending, $this->commissions($held)->first()?->status);
        $this->assertSame(CommissionStatus::Pending, $this->commissions($disputed)->first()?->status);
        $this->assertSame('1000.00', $this->wallet()['pending']);
    }

    public function test_orders_without_attribution_earn_nothing(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1], viaLinks: false));

        $this->assertCount(0, $this->commissions($order));
        $this->assertSame([], $this->wallet());
    }
}
