<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\PermissionService;
use Tests\Feature\Auth\AuthTestCase;

/**
 * P26 / mandatory test 3: everything a marketer may never do (BR-001 to BR-013), in one place.
 *
 * Marketers use the app API (bearer token). Every admin route already refuses them (PermissionMatrixTest), so
 * the remaining risk is an app route that writes store data. This test reads the route table: outside /admin, no
 * route may create or change products, prices, stock, commission rules, shipments, other people's orders, or
 * payout decisions. The ownership checks (BR-009, BR-013) have their own tests, listed in docs/qa/test-matrix.md.
 */
class MarketerForbiddenActionsTest extends AuthTestCase
{
    private const WRITE = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * App routes that write and are allowed, each for the user's own data only.
     *
     * @var list<string>
     */
    private const ALLOWED_APP_WRITES = [
        'orders',                                   // a customer's own order (the store is the seller, BR-006)
        'orders/{}/cancel',                         // the customer's own order, before preparation
        'orders/{}/payment/transfer-attempts',      // proof for the customer's own order
        'payouts',                                  // a request only; approval and payment are admin (BR-010)
        'payouts/{}/cancel',                        // the marketer's own request, before review (D-122)
        'payouts/preview',
        'payout-accounts', 'payout-accounts/{}', 'payout-accounts/request-otp',
        'referrals/links', 'referrals/links/{}/disable', 'referrals/links/{}/enable', 'referrals/commission-estimate',
        'referrals/visitors', 'referrals/visits', 'referrals/redeem-code', 'referrals/install-referrer',
    ];

    /** @return list<array{method: string, uri: string}> writes outside /admin, as "uri" without api/v1/ */
    private function appWrites(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/') || str_starts_with($uri, 'api/v1/admin') || str_starts_with($uri, 'api/v1/_test')) {
                continue;
            }
            foreach (array_intersect($route->methods(), self::WRITE) as $method) {
                $out[] = ['method' => $method, 'uri' => (string) preg_replace('#\{[^}]+\}#', '{}', substr($uri, strlen('api/v1/')))];
            }
        }

        return $out;
    }

    /** @param  list<array{method: string, uri: string}>  $writes */
    private function matching(array $writes, string $pattern): array
    {
        return array_values(array_map(
            fn (array $w) => "{$w['method']} {$w['uri']}",
            array_filter($writes, fn (array $w) => preg_match($pattern, $w['uri']) === 1 && ! in_array($w['uri'], self::ALLOWED_APP_WRITES, true)),
        ));
    }

    public function test_br_002_to_005_no_app_route_creates_or_prices_products_or_opens_a_store(): void
    {
        $writes = $this->appWrites();
        $this->assertNotEmpty($writes);
        $this->assertSame([], $this->matching($writes, '#(^|/)(products|categories|prices|stores?|shops?|listings)(/|$)#'));
    }

    public function test_br_007_no_app_route_touches_stock_or_warehouses(): void
    {
        $this->assertSame([], $this->matching($this->appWrites(), '#(inventory|stock|warehouses?)#'));
    }

    public function test_br_008_no_app_route_sets_or_changes_a_commission(): void
    {
        $this->assertSame([], $this->matching($this->appWrites(), '#commission#'));
    }

    public function test_br_009_and_br_010_no_app_route_changes_order_status_payments_or_decides_payouts(): void
    {
        $writes = $this->appWrites();
        $this->assertSame([], $this->matching($writes, '#^orders/\{\}/(status|ship|deliver|collect|cod|refund|items)#'));
        $this->assertSame([], $this->matching($writes, '#^payments?/#'));
        $this->assertSame([], $this->matching($writes, '#payouts/\{\}/(approve|reject|mark-paid|mark-failed|pay)#'));
        $this->assertSame([], $this->matching($writes, '#(wallets?/\{\}/adjust|ledger)#'));
    }

    public function test_br_011_no_app_route_touches_shipments(): void
    {
        $this->assertSame([], $this->matching($this->appWrites(), '#(shipments?|deliver)#'));
    }

    public function test_br_012_the_marketer_role_carries_no_admin_permission_and_is_not_staff(): void
    {
        $reseller = Role::query()->where('code', 'reseller')->firstOrFail();
        $this->assertSame(0, $reseller->permissions()->count(), 'the reseller role must hold no admin permission');

        $marketer = $this->userWithRoles(['customer', 'reseller']);
        $this->assertFalse(app(PermissionService::class)->isStaff($marketer));
        $this->actingAsStaff($marketer)->getJson('/api/v1/admin/me')->assertForbidden();
    }
}
