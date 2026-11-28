<?php

namespace Tests\Feature\Reports;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Enums\OrderPaymentMethod;
use Tests\Feature\Commissions\CommissionTestCase;

/** P20 batch 2: customer management, the admin dashboard per currency and the marketer dashboard (D-157). */
class CustomersAndDashboardTest extends CommissionTestCase
{
    private function asStaff(string $role): static
    {
        return $this->actingAsStaff($this->userWithRoles([$role]));
    }

    public function test_customer_list_search_detail_and_privacy_of_staff(): void
    {
        $this->customer->forceFill(['name' => 'سلمى ناصر'])->save();
        $this->collect($this->order([$this->pot->id => 2]));
        $this->order([$this->pan->id => 1], currency: 'SAR');
        $staff = $this->userWithRoles(['customer', 'orders_officer']); // has the customer role but is staff

        $this->asStaff('customer_service');
        $list = $this->getJson('/api/v1/admin/customers', self::ORIGIN)->assertOk();
        $ids = collect($list->json('data'))->pluck('id');
        $this->assertContains($this->customer->public_id, $ids);
        $this->assertContains($this->marketer->public_id, $ids);
        $this->assertNotContains($staff->public_id, $ids);
        $this->assertNotContains($this->admin->public_id, $ids);

        $this->getJson('/api/v1/admin/customers?q=سلمى', self::ORIGIN)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.orders_count', 2)->assertJsonPath('data.0.is_marketer', false);
        $this->getJson('/api/v1/admin/customers?q='.substr((string) $this->marketer->phone, -6), self::ORIGIN)->assertJsonPath('data.0.is_marketer', true);
        $this->getJson("/api/v1/admin/customers/{$staff->public_id}", self::ORIGIN)->assertNotFound();

        $detail = $this->getJson("/api/v1/admin/customers/{$this->customer->public_id}", self::ORIGIN)->assertOk()
            ->assertJsonCount(2, 'data.recent_orders')->assertJsonCount(2, 'data.addresses')
            ->assertJsonPath('data.recent_reviews', []);
        $totals = collect($detail->json('data.totals'))->keyBy('currency');
        $this->assertSame(['currency' => 'YER', 'orders' => 1, 'total' => '21000.00'], $totals['YER']); // 2 × 10000 + 1000 delivery
        $this->assertSame('SAR', $totals['SAR']['currency']); // per currency, never summed (D-M14)

        $this->asStaff('finance_staff');
        $this->getJson('/api/v1/admin/customers', self::ORIGIN)->assertForbidden();
    }

    public function test_suspending_a_customer_ends_sessions_and_blocks_sign_in_until_reactivated(): void
    {
        $token = $this->customer->createToken('phone')->plainTextToken;
        $this->customer->forceFill(['password' => 'Secret-123'])->save();

        $this->asStaff('customer_service');
        $this->postJson("/api/v1/admin/customers/{$this->customer->public_id}/suspend", ['suspended' => true, 'reason' => 'x'], self::ORIGIN)->assertForbidden(); // view only

        $this->actingAsStaff($this->admin);
        $this->postJson("/api/v1/admin/customers/{$this->customer->public_id}/suspend", ['suspended' => true], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/admin/customers/{$this->customer->public_id}/suspend", ['suspended' => true, 'reason' => 'احتيال مشتبه'], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->customer->id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'customers.suspended', 'actor_id' => $this->admin->id]);
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->flushHeaders();
        $this->postJson('/api/v1/auth/login', ['phone' => $this->customer->phone, 'password' => 'Secret-123', 'device_name' => 'phone'])->assertStatus(403);

        $this->actingAsStaff($this->admin);
        $this->postJson("/api/v1/admin/customers/{$this->customer->public_id}/suspend", ['suspended' => false], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertDatabaseHas('audit_logs', ['action' => 'customers.reactivated']);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['phone' => $this->customer->phone, 'password' => 'Secret-123', 'device_name' => 'phone'])->assertOk();

        // Staff accounts are not handled here.
        $this->actingAsStaff($this->admin);
        $this->postJson("/api/v1/admin/customers/{$this->admin->public_id}/suspend", ['suspended' => true, 'reason' => 'x'], self::ORIGIN)->assertNotFound();
    }

    public function test_the_admin_dashboard_keeps_currencies_apart_and_matches_the_raw_rows(): void
    {
        $yer = $this->collect($this->order([$this->pot->id => 2]));       // delivered, 2 × 300 commission
        $this->order([$this->pan->id => 1]);                              // confirmed (COD), counts as a sale
        $sar = $this->collect($this->order([$this->pot->id => 1], currency: 'SAR'));
        $this->order([$this->pot->id => 1], OrderPaymentMethod::WalletTransfer); // pending payment: not a sale

        Cache::flush();
        $this->asStaff('store_admin');
        $data = $this->getJson('/api/v1/admin/dashboard', self::ORIGIN)->assertOk()->json('data');
        $sales = collect($data['sales'])->keyBy('currency');

        $raw = fn (string $c) => DB::table('orders')->where('currency', $c)->whereIn('status', ['confirmed', 'preparing', 'shipped', 'delivered']);
        $this->assertSame(bcadd((string) $raw('YER')->sum('grand_total'), '0', 2), $sales['YER']['total']);
        $this->assertSame($raw('YER')->count(), $sales['YER']['orders']);
        $this->assertSame(bcadd((string) $raw('SAR')->sum('grand_total'), '0', 2), $sales['SAR']['total']);
        $this->assertSame(2, $sales['YER']['orders']);

        $earnings = collect($data['earnings'])->keyBy('currency');
        $commissionYer = (string) DB::table('commissions')->where('currency', 'YER')->whereNotIn('status', ['cancelled', 'reversed'])->sum('net_amount');
        $this->assertSame(bcadd($commissionYer, '0', 2), $earnings['YER']['commissions']);
        $this->assertSame(bcsub('20000', $commissionYer, 2), $earnings['YER']['net_after_commissions']);
        $this->assertSame(1, $data['orders_by_status']['pending_payment']);
        $this->assertSame(2, $data['active_products']);
        $this->assertSame(['active' => 1], $data['marketers']);
        $this->assertNotEmpty($data['sales_chart']);
        $this->assertSame(60, $data['cached_for_seconds']);
        $this->assertNotNull($yer->id + $sar->id);

        $this->getJson('/api/v1/admin/dashboard?from=2026-01-01&to=2027-12-31', self::ORIGIN)->assertUnprocessable();
        foreach (['finance_staff', 'warehouse_staff', 'customer_service'] as $role) {
            $this->asStaff($role);
            $this->getJson('/api/v1/admin/dashboard', self::ORIGIN)->assertForbidden();
        }
    }

    public function test_the_marketer_dashboard_shows_marketing_figures_only(): void
    {
        $this->collect($this->order([$this->pot->id => 2]));
        $this->collect($this->order([$this->pan->id => 1], currency: 'SAR'));

        $this->app['auth']->forgetGuards();
        $response = $this->bearer($this->marketer)->getJson('/api/v1/reseller/dashboard')->assertOk();
        $data = $response->json('data');
        $this->assertSame(2, $data['links']);
        $this->assertSame(DB::table('referral_clicks')->count(), $data['clicks']['total']);
        $byCurrency = collect($data['currencies'])->keyBy('currency');
        $this->assertSame(1, $byCurrency['YER']['attributed_orders']);
        $this->assertSame('600.00', $byCurrency['YER']['commissions']['approved']['total']);
        $this->assertSame('600.00', $byCurrency['YER']['wallet']['approved']);
        $this->assertArrayHasKey('SAR', $byCurrency->all());

        $body = (string) $response->getContent();
        foreach (['grand_total', 'items_subtotal', 'sales', $this->customer->name, (string) $this->customer->phone] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body);
        }

        $this->bearer($this->customer)->getJson('/api/v1/reseller/dashboard')->assertForbidden();
    }
}
