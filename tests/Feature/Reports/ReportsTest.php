<?php

namespace Tests\Feature\Reports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Orders\Enums\OrderPaymentMethod;
use Tests\Feature\Commissions\CommissionTestCase;

/** P20 batch 3: the nine reports per currency, the unified view, permissions and CSV export (D-151 to D-154). */
class ReportsTest extends CommissionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // YER and SAR sales, delivered; a cancelled order; a marketer commission on each.
        $this->collect($this->order([$this->pot->id => 2, $this->pan->id => 1])); // 2×10000 + 20000
        $this->collect($this->order([$this->pot->id => 1], currency: 'SAR'));       // 70
        $cancel = $this->order([$this->pan->id => 1], OrderPaymentMethod::WalletTransfer);
        DB::table('orders')->where('id', $cancel->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => 'test']);
    }

    private function report(string $path, string $role = 'system_admin'): TestResponse
    {
        $this->actingAsStaff($this->userWithRoles([$role]));

        return $this->getJson('/api/v1/admin/'.$path, self::ORIGIN);
    }

    public function test_prompt_18_two_currencies_give_two_totals_and_no_unified_view_without_a_rate(): void
    {
        $response = $this->report('reports/sales')->assertOk()->assertJsonPath('data.unified', null);
        $this->assertSame(['SAR' => '72.00', 'YER' => '41000.00'], $response->json('data.totals_by_currency')); // items + delivery fees (SAR pot = 10000 × 0.0067 = 67, D-164)
        $rows = collect($response->json('data.rows'))->keyBy('currency');
        $this->assertSame('40000.00', $rows['YER']['items_total']);
        $this->assertSame('1000.00', $rows['YER']['delivery_fees']);
        $this->assertSame(3, $rows['YER']['units']);

        $this->report('reports/sales?convert_to=YER')->assertUnprocessable()->assertJsonValidationErrors('rates');
        $this->report('reports/sales?convert_to=YER&rates[USD]=1')->assertUnprocessable(); // SAR still has no rate

        $unified = $this->report('reports/sales?convert_to=YER&rates[SAR]=150')->assertOk()->json('data.unified');
        $this->assertSame('51800.00', $unified['total']); // 41000 + 72 × 150
        $this->assertSame(['from' => 'SAR', 'to' => 'YER', 'rate' => '150', 'source' => 'request'], array_intersect_key($unified['rates'][0], array_flip(['from', 'to', 'rate', 'source'])));

        // rates=stored uses the rate in force and names it.
        $this->report('reports/sales?convert_to=YER&rates=stored')->assertUnprocessable(); // no SAR→YER rate yet
        $this->actingAs($this->admin);
        $stored = app(ExchangeRateService::class)->record('SAR', 'YER', '149.5', 'البنك المركزي', null, now()->addDays(10));
        $unified = $this->report('reports/sales?convert_to=YER&rates=stored')->assertOk()->json('data.unified');
        $this->assertSame('51764.00', $unified['total']);
        $this->assertSame($stored->id, $unified['rates'][0]['exchange_rate_id']);
        $this->assertSame('البنك المركزي', $unified['rates'][0]['source']);

        $this->report('reports/orders?convert_to=YER&rates[SAR]=1')->assertUnprocessable()->assertJsonValidationErrors('convert_to');
    }

    public function test_figures_match_the_raw_rows(): void
    {
        $sales = collect($this->report('reports/sales?currency=YER')->json('data.rows'))->keyBy('currency');
        $raw = DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->where('o.currency', 'YER')
            ->whereIn('o.status', ['confirmed', 'preparing', 'shipped', 'delivered'])->sum('i.line_total');
        $this->assertSame(bcadd((string) $raw, '0', 2), $sales['YER']['items_total']);
        $this->assertArrayNotHasKey('SAR', $sales->all());

        // Commissions per product and per marketer equal the commissions rows, per currency.
        foreach (['product', 'marketer'] as $by) {
            $rows = collect($this->report("reports/commissions?group_by={$by}")->assertOk()->json('data.rows'));
            foreach (['YER', 'SAR'] as $currency) {
                $expected = (string) DB::table('commissions')->where('currency', $currency)->sum('net_amount');
                $this->assertSame(bcadd($expected, '0', 2), bcadd((string) $rows->where('currency', $currency)->sum(fn ($r) => (float) $r['net']), '0', 2), "{$by} {$currency}");
            }
        }
        $byProduct = collect($this->report('reports/commissions?group_by=product&currency=YER')->json('data.rows'))->keyBy(fn ($r) => $r['product']['id']);
        $this->assertSame('600.00', $byProduct[$this->pot->public_id]['net']); // 2 × 300 fixed
        $this->assertSame('700.00', $byProduct[$this->pan->public_id]['net']);

        $orders = collect($this->report('reports/orders')->json('data.rows'));
        $this->assertSame(1, $orders->where('status', 'cancelled')->sum('orders'));
        $top = collect($this->report('reports/top-products?currency=YER')->json('data.rows'));
        $this->assertSame($this->pot->public_id, $top[0]['product']['id']);
        $this->assertSame(2, $top[0]['units']);

        $finance = collect($this->report('reports/finance')->json('data.rows'))->keyBy('currency');
        $this->assertSame('41000.00', $finance['YER']['payments_received']);
        $this->assertSame('1300.00', $finance['YER']['commissions']);
        $this->assertSame('39700.00', $finance['YER']['net_after_commissions']);

        $cancellations = collect($this->report('reports/cancellations-returns')->json('data.rows'));
        $this->assertSame(1, $cancellations->where('type', 'order')->where('status', 'cancelled')->sum('count'));

        $affiliate = $this->report('affiliate-stats')->assertOk()->json('data.rows.0');
        $this->assertSame($this->marketer->public_id, $affiliate['marketer']['id']);
        $this->assertSame(DB::table('referral_clicks')->count(), $affiliate['clicks']);
        $this->assertSame(2, $affiliate['attributed_orders']);
        $this->assertNotNull($affiliate['conversion_rate']);

        $inventory = collect($this->report('reports/inventory')->json('data.rows'))->keyBy(fn ($r) => $r['product']['id']);
        $this->assertSame(47, $inventory[$this->pot->public_id]['on_hand']); // 50 − 3 delivered
        $this->assertArrayNotHasKey('totals', $inventory[$this->pot->public_id]);

        $this->report('reports/payouts')->assertOk();
        $this->report('reports/unknown')->assertNotFound();
        $this->report('reports/sales?from=2026-01-01&to=2027-06-01')->assertUnprocessable();
        $this->report('reports/sales?currency=XXX')->assertUnprocessable();
    }

    public function test_permissions_per_report(): void
    {
        $finance = ['reports/finance', 'reports/commissions', 'reports/payouts', 'affiliate-stats'];
        foreach ($finance as $path) {
            $this->report($path, 'finance_staff')->assertOk();
        }
        $this->report('reports/sales', 'finance_staff')->assertForbidden();
        $this->report('settings', 'finance_staff')->assertForbidden();

        foreach (['reports/sales', 'reports/orders', 'reports/top-products', 'reports/cancellations-returns', 'reports/inventory'] as $path) {
            $this->report($path, 'store_admin')->assertOk();
        }
        $this->report('reports/finance', 'store_admin')->assertForbidden();

        // The warehouse sees the inventory report only.
        $this->report('reports/inventory', 'warehouse_staff')->assertOk();
        foreach (['reports/sales', 'reports/orders', 'reports/finance', 'reports/commissions', 'affiliate-stats', 'dashboard'] as $path) {
            $this->report($path, 'warehouse_staff')->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->marketer)->getJson('/api/v1/admin/reports/sales')->assertForbidden();
    }

    public function test_csv_export_runs_on_the_queue_and_is_for_the_requester_only(): void
    {
        Storage::fake('local', ['serve' => true]);
        $staff = $this->userWithRoles(['finance_staff']);
        $this->actingAsStaff($staff);
        $id = $this->postJson('/api/v1/admin/reports/commissions/exports?group_by=product', [], self::ORIGIN)->assertStatus(202)
            ->assertJsonPath('data.status', 'queued')->json('data.id');
        $this->postJson('/api/v1/admin/reports/sales/exports', [], self::ORIGIN)->assertForbidden(); // report permission applies

        $ready = $this->getJson("/api/v1/admin/report-exports/{$id}", self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertNotNull($ready->json('data.download.url'));
        $file = DB::table('private_files')->where('purpose', 'report_export')->first();
        $this->assertNotNull($file);
        $this->assertNotNull($file->delete_after);
        $csv = (string) Storage::disk('local')->get($file->path);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('currency,status,product.id,product.name,count,gross,reversed,net,paid', $csv);
        $this->assertStringContainsString($this->pot->public_id, $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'reports.export_requested', 'actor_id' => $staff->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'reports.export_downloaded', 'actor_id' => $staff->id]);

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->getJson("/api/v1/admin/report-exports/{$id}", self::ORIGIN)->assertNotFound(); // another staff member
        $this->getJson('/api/v1/admin/report-exports/nope', self::ORIGIN)->assertNotFound();
    }
}
