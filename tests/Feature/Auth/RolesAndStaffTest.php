<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Modules\Audit\Models\AuditLog;
use Modules\Auth\Models\Role;

/** Roles and staff management: System Admin only (D-58), with permission-cache invalidation. */
class RolesAndStaffTest extends AuthTestCase
{
    public function test_only_system_admin_manages_roles_and_staff(): void
    {
        $this->actingAsStaff($this->userWithRoles(['store_admin']))->getJson('/api/v1/admin/roles')->assertForbidden();
        $this->actingAsStaff($this->userWithRoles(['store_admin']))->getJson('/api/v1/admin/staff')->assertForbidden();

        $this->actingAsStaff($this->userWithRoles(['system_admin']))->getJson('/api/v1/admin/roles')
            ->assertOk()->assertJsonCount(9, 'data');
        $this->actingAsStaff($this->userWithRoles(['system_admin']))->getJson('/api/v1/admin/permissions')
            ->assertOk()->assertJsonCount(46, 'data'); // 45 + promotions.manage (D-162)
    }

    public function test_new_role_and_permission_changes_take_effect_immediately(): void
    {
        $admin = $this->userWithRoles(['system_admin']);

        $this->actingAsStaff($admin)->postJson('/api/v1/admin/roles', [
            'code' => 'marketing_viewer', 'name' => 'Marketing viewer', 'permissions' => ['products.view'],
        ])->assertCreated()->assertJsonPath('data.permissions', ['products.view']);

        $staff = $this->userWithRoles(['marketing_viewer']);
        $this->assertTrue($staff->can('products.view'));
        $this->assertFalse($staff->can('orders.view'));

        $role = Role::query()->where('code', 'marketing_viewer')->firstOrFail();
        $this->actingAsStaff($admin)->patchJson("/api/v1/admin/roles/{$role->id}", ['permissions' => ['orders.view']])->assertOk();

        // The cached permissions were invalidated by the change.
        $this->assertTrue($staff->fresh()->can('orders.view'));
        $this->assertFalse($staff->fresh()->can('products.view'));
        $this->assertTrue(AuditLog::query()->where('action', 'roles.updated')->where('subject_id', $role->id)->exists());
    }

    public function test_system_role_permissions_cannot_be_changed(): void
    {
        $admin = $this->userWithRoles(['system_admin']);
        $systemAdmin = Role::query()->where('code', 'system_admin')->firstOrFail();

        $this->actingAsStaff($admin)->patchJson("/api/v1/admin/roles/{$systemAdmin->id}", ['permissions' => []])
            ->assertStatus(409)->assertJsonPath('code', 'CONFLICT_STATE');
    }

    public function test_unknown_permission_is_rejected(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']))
            ->postJson('/api/v1/admin/roles', ['code' => 'x_role', 'name' => 'X', 'permissions' => ['does.not_exist']])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['permissions.0']]);
    }

    public function test_system_admin_creates_staff_and_sets_roles(): void
    {
        $admin = $this->userWithRoles(['system_admin']);

        $response = $this->actingAsStaff($admin)->postJson('/api/v1/admin/staff', [
            'name' => 'Sara', 'phone' => '775555555', 'password' => 'Staff-pass-2026', 'roles' => ['orders_officer'],
        ]);
        $response->assertCreated()->assertJsonPath('data.roles', ['orders_officer'])->assertJsonMissingPath('data.password');

        $staff = User::query()->where('phone', '+967775555555')->firstOrFail();
        $this->assertTrue(Hash::check('Staff-pass-2026', $staff->password));

        $this->actingAsStaff($admin)->putJson("/api/v1/admin/staff/{$staff->public_id}/roles", ['roles' => ['finance_staff']])
            ->assertOk()->assertJsonPath('data.roles', ['finance_staff']);
        $this->assertTrue($staff->fresh()->can('payouts.view'));
        $this->assertFalse($staff->fresh()->can('orders.cancel'));
        $this->assertTrue(AuditLog::query()->where('action', 'staff.roles.updated')->where('subject_id', $staff->id)->exists());
    }

    public function test_staff_cannot_be_given_customer_or_reseller_roles(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']))->postJson('/api/v1/admin/staff', [
            'name' => 'Sara', 'phone' => '775555556', 'password' => 'Staff-pass-2026', 'roles' => ['reseller'],
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['roles.0']]);
    }

    public function test_the_last_system_admin_keeps_the_role(): void
    {
        $admin = $this->userWithRoles(['system_admin']);

        $this->actingAsStaff($admin)->putJson("/api/v1/admin/staff/{$admin->public_id}/roles", ['roles' => ['store_admin']])
            ->assertStatus(409)->assertJsonPath('code', 'CONFLICT_STATE');
    }
}
