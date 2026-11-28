<?php

namespace Tests\Feature\Commissions;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Modules\Commissions\Listeners\CreateCommissionsOnPayment;
use Modules\Orders\Events\OrderPaid;
use Modules\Orders\Models\Order;

/**
 * P26 / F-01: OrderPaid runs after the payment transaction commits. If creating the commissions fails at that
 * moment, the payment stays paid with no commission. The retry with the same key and the hourly
 * commissions:repair-missing command create them through the normal path, once, with the ledger in step
 * (the ledger reconciliation in CommissionTestCase::tearDown runs after each test).
 */
class MissingCommissionRepairTest extends CommissionTestCase
{
    /** The commission listener fails, as a dropped database connection would right after the payment. */
    private function failCommissionCreation(): void
    {
        $this->app->bind(CreateCommissionsOnPayment::class, fn () => new class
        {
            public function handle(OrderPaid $event): void
            {
                throw new \RuntimeException('simulated failure after the payment committed');
            }
        });
    }

    private function restoreCommissionCreation(): void
    {
        $this->app->offsetUnset(CreateCommissionsOnPayment::class);
    }

    /** Collection that fails after the payment: paid, delivered, and no commission. */
    private function collectWithFailure(Order $order, string $key): void
    {
        $this->ship($order);
        $this->failCommissionCreation();
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => $this->amount($order)], self::ORIGIN + ['Idempotency-Key' => $key])
            ->assertStatus(500);
        $this->restoreCommissionCreation();
        $this->app['auth']->forgetGuards();

        $this->assertSame('paid', DB::table('payments')->where('order_id', $order->id)->value('status'));
        $this->assertSame('delivered', $order->refresh()->status->value);
        $this->assertCount(0, $this->commissions($order), 'the failure leaves the order without commissions');
    }

    public function test_the_hourly_command_creates_the_missing_commissions_once(): void
    {
        $order = $this->order([$this->pot->id => 2, $this->pan->id => 1]);
        $this->collectWithFailure($order, 'cc-failure-key-0001');

        $this->artisan('commissions:repair-missing')->expectsOutputToContain('Commissions created: 2')->assertSuccessful();

        $commissions = $this->commissions($order);
        $this->assertSame(['approved', 'approved'], $commissions->map(fn ($c) => $c->status->value)->all(), 'COD: delivered, so approved');
        $this->assertSame('1300.00', bcadd((string) $commissions[0]->net_amount, (string) $commissions[1]->net_amount, 2));
        $this->assertSame('1300.00', $this->wallet()['approved']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'commissions.repaired']);

        // A second run finds nothing to do.
        $this->artisan('commissions:repair-missing')->expectsOutputToContain('Commissions created: 0')->assertSuccessful();
        $this->assertCount(2, $this->commissions($order));
    }

    /** A replay announces nothing again (one OrderPaid per payment, CodPaymentTest); the hourly job repairs. */
    public function test_a_staff_retry_changes_nothing_and_the_job_still_repairs(): void
    {
        $order = $this->order([$this->pot->id => 2, $this->pan->id => 1]);
        $this->collectWithFailure($order, 'cc-failure-key-0002');

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => $this->amount($order)], self::ORIGIN + ['Idempotency-Key' => 'cc-failure-key-0002'])
            ->assertOk();
        $this->app['auth']->forgetGuards();
        $this->assertCount(0, $this->commissions($order));

        $this->artisan('commissions:repair-missing')->assertSuccessful();
        $this->assertCount(2, $this->commissions($order));
        $this->assertSame('1300.00', $this->wallet()['approved']);
        $this->assertSame(1, DB::table('payment_status_history')->where('payment_id', DB::table('payments')->where('order_id', $order->id)->value('id'))->where('to_status', 'paid')->count(), 'still one payment');
    }

    public function test_the_repair_leaves_alone_what_must_not_earn_or_needs_a_person(): void
    {
        // A healthy order: nothing missing.
        $healthy = $this->collect($this->order([$this->pot->id => 1]));
        $this->assertCount(1, $this->commissions($healthy));

        // The marketer's own purchase, even with an injected attribution (D-13).
        $own = $this->order([$this->pot->id => 1], buyer: $this->marketer);
        $snapshot = DB::table('order_items')->where('order_id', $healthy->id)
            ->first(['referral_attribution_id', 'commission_type', 'commission_rule_id', 'commission_unit_amount', 'commission_base_amount', 'commission_amount_source']);
        DB::table('order_items')->where('order_id', $own->id)->update((array) $snapshot);
        $this->collectWithFailure($own, 'cc-failure-key-0003');

        // A failed order whose line was already partly returned: left for finance, not paid for returned units.
        $returned = $this->order([$this->pan->id => 2]);
        $this->collectWithFailure($returned, 'cc-failure-key-0004');
        DB::table('order_items')->where('order_id', $returned->id)->update(['returned_quantity' => 1]);

        $this->artisan('commissions:repair-missing')
            ->expectsOutputToContain('Commissions created: 0. Orders for finance review: 1.')
            ->assertSuccessful();
        $this->assertCount(0, $this->commissions($own));
        $this->assertCount(0, $this->commissions($returned));
        $this->assertCount(1, $this->commissions($healthy));
    }

    public function test_the_command_is_scheduled_hourly_before_availability(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->map(fn ($e) => [$e->command, $e->expression])->filter(fn ($e) => str_contains((string) $e[0], 'commissions:'))->values();

        $repair = $events->search(fn ($e) => str_contains((string) $e[0], 'commissions:repair-missing'));
        $available = $events->search(fn ($e) => str_contains((string) $e[0], 'commissions:make-available'));
        $this->assertNotFalse($repair);
        $this->assertSame('0 * * * *', $events[$repair][1]);
        $this->assertLessThan($available, $repair);
    }
}
