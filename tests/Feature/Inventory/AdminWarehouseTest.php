<?php

namespace Tests\Feature\Inventory;

use Modules\Catalog\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Tests\Feature\Auth\AuthTestCase;

/** P10 batch 1: warehouses (inventory.view to read, warehouses.manage to change). */
class AdminWarehouseTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    public function test_system_admin_manages_warehouses(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));

        $id = $this->postJson('/api/v1/admin/warehouses', ['code' => 'SAN-1', 'name' => 'مستودع صنعاء', 'city' => 'صنعاء', 'priority' => 1], self::ORIGIN)
            ->assertCreated()->assertJsonPath('data.is_active', true)->assertJsonPath('data.priority', 1)->json('data.id');

        $this->patchJson("/api/v1/admin/warehouses/{$id}", ['is_active' => false], self::ORIGIN)->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson('/api/v1/admin/warehouses', ['code' => 'SAN-1', 'name' => 'x'], self::ORIGIN)->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', ['action' => 'warehouses.updated']);
    }

    public function test_warehouse_with_stock_cannot_be_deleted(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));
        $used = Warehouse::factory()->create();
        app(StockService::class)->receive(Product::factory()->create(), $used, 1);
        $empty = Warehouse::factory()->create();

        $this->deleteJson("/api/v1/admin/warehouses/{$used->id}", [], self::ORIGIN)->assertConflict();
        $this->deleteJson("/api/v1/admin/warehouses/{$empty->id}", [], self::ORIGIN)->assertOk();
    }

    public function test_warehouse_staff_can_view_but_not_manage(): void
    {
        $this->actingAsStaff($this->userWithRoles(['warehouse_staff']));

        $this->getJson('/api/v1/admin/warehouses', self::ORIGIN)->assertOk();
        $this->postJson('/api/v1/admin/warehouses', ['code' => 'X', 'name' => 'x'], self::ORIGIN)->assertForbidden();
    }

    public function test_finance_staff_and_customers_have_no_access(): void
    {
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->getJson('/api/v1/admin/warehouses', self::ORIGIN)->assertForbidden();

        $this->bearer($this->customer())->getJson('/api/v1/admin/warehouses')->assertForbidden();
    }
}
