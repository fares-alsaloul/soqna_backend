<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

/** P08 acceptance 3 and the access rules: admin panel, permissions, CSRF. */
class AccessControlTest extends AuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Placeholder routes for areas built in later phases (reseller P11, finance P17, products P09).
        Route::middleware(['api', 'auth:sanctum', 'role:reseller'])->get('/api/v1/_test/reseller-area', fn () => ['ok' => true]);
        Route::middleware(['api', 'auth:sanctum', 'staff', 'permission:payouts.view'])->get('/api/v1/_test/admin/finance', fn () => ['ok' => true]);
        Route::middleware(['api', 'auth:sanctum', 'staff', 'permission:products.manage'])->post('/api/v1/_test/admin/products', fn () => ['ok' => true]);
    }

    public function test_customer_gets_403_on_reseller_and_admin_routes(): void
    {
        $customer = $this->customer();

        $this->bearer($customer)->getJson('/api/v1/_test/reseller-area')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->bearer($customer)->getJson('/api/v1/admin/me')->assertForbidden()->assertJsonPath('code', 'ADMIN_ACCESS_DENIED');
        $this->bearer($customer)->getJson('/api/v1/admin/roles')->assertForbidden();
    }

    public function test_user_without_admin_role_cannot_sign_in_to_the_panel(): void
    {
        $this->customer(['phone' => '+967771111111', 'password' => Hash::make('secret-pass-1')]);

        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/v1/admin/auth/login', ['phone' => '+967771111111', 'password' => 'secret-pass-1'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ADMIN_ACCESS_DENIED');
    }

    public function test_staff_signs_in_to_the_panel_with_a_session(): void
    {
        $this->userWithRoles(['orders_officer'], ['phone' => '+967772222222', 'password' => Hash::make('secret-pass-1')]);

        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/v1/admin/auth/login', ['phone' => '+967772222222', 'password' => 'secret-pass-1'])
            ->assertOk()
            ->assertJsonPath('data.roles', ['orders_officer'])
            ->assertJsonPath('data.permissions', fn (array $p) => in_array('orders.view', $p, true) && ! in_array('roles.manage', $p, true));

        $this->getJson('/api/v1/admin/me', ['Origin' => 'http://localhost:3000'])->assertOk();
    }

    public function test_panel_login_needs_the_panel_origin(): void
    {
        $this->userWithRoles(['system_admin'], ['phone' => '+967773333333', 'password' => Hash::make('secret-pass-1')]);

        // No session for requests that do not come from SANCTUM_STATEFUL_DOMAINS.
        $this->postJson('/api/v1/admin/auth/login', ['phone' => '+967773333333', 'password' => 'secret-pass-1'])->assertForbidden();
    }

    public function test_mobile_token_of_a_staff_member_is_refused_on_admin_routes(): void
    {
        $admin = $this->userWithRoles(['system_admin']);

        $this->bearer($admin)->getJson('/api/v1/admin/roles')->assertForbidden()->assertJsonPath('code', 'ADMIN_ACCESS_DENIED');
    }

    public function test_warehouse_staff_cannot_reach_finance_and_finance_cannot_edit_products(): void
    {
        $warehouse = $this->userWithRoles(['warehouse_staff']);
        $finance = $this->userWithRoles(['finance_staff']);

        $this->actingAsStaff($warehouse)->getJson('/api/v1/_test/admin/finance')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->actingAsStaff($finance)->getJson('/api/v1/_test/admin/finance')->assertOk();
        $this->actingAsStaff($finance)->postJson('/api/v1/_test/admin/products')->assertForbidden();
        $this->actingAsStaff($this->userWithRoles(['products_manager']))->postJson('/api/v1/_test/admin/products')->assertOk();
    }

    public function test_suspended_staff_is_refused(): void
    {
        $staff = $this->userWithRoles(['system_admin'], ['status' => 'suspended']);

        $this->actingAsStaff($staff)->getJson('/api/v1/admin/me')->assertForbidden()->assertJsonPath('code', 'ACCOUNT_SUSPENDED');
    }

    public function test_admin_request_without_csrf_token_is_rejected(): void
    {
        // Laravel skips CSRF checks while running tests; this subclass turns them back on.
        config(['sanctum.middleware.validate_csrf_token' => CsrfAlwaysOn::class]);
        $this->userWithRoles(['system_admin'], ['phone' => '+967774444444', 'password' => Hash::make('secret-pass-1')]);

        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/v1/admin/auth/login', ['phone' => '+967774444444', 'password' => 'secret-pass-1'])
            ->assertStatus(419);
    }
}

class CsrfAlwaysOn extends ValidateCsrfToken
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
