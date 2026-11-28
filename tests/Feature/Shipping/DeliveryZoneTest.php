<?php

namespace Tests\Feature\Shipping;

use Illuminate\Support\Carbon;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Models\DeliveryZoneFee;
use Tests\Feature\Auth\AuthTestCase;

/** P13 batch 1: delivery zones and fees (D-29), moved from P15 because checkout needs them. */
class DeliveryZoneTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    public function test_store_admin_manages_zones_and_fees(): void
    {
        $this->actingAsStaff($this->userWithRoles(['store_admin']));

        $id = $this->postJson('/api/v1/admin/delivery-zones', ['city' => 'صنعاء', 'area' => 'حدة'], self::ORIGIN)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/delivery-zones', ['city' => 'صنعاء', 'area' => 'حدة'], self::ORIGIN)->assertUnprocessable();

        $this->postJson("/api/v1/admin/delivery-zones/{$id}/fees", ['currency' => 'YER', 'amount' => '1500'], self::ORIGIN)->assertCreated();
        $this->postJson("/api/v1/admin/delivery-zones/{$id}/fees", ['currency' => 'YER', 'amount' => '15.5'], self::ORIGIN)->assertUnprocessable();
        $this->postJson("/api/v1/admin/delivery-zones/{$id}/fees", ['currency' => 'SAR', 'amount' => '0'], self::ORIGIN)->assertCreated();

        $this->getJson('/api/v1/admin/delivery-zones', self::ORIGIN)->assertOk()
            ->assertJsonPath('data.0.fees', [['amount' => '0.00', 'currency' => 'SAR'], ['amount' => '1500.00', 'currency' => 'YER']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'delivery_zones.fee_created']);
    }

    public function test_fee_history_is_append_only_and_scheduled_fees_wait(): void
    {
        $this->actingAsStaff($this->userWithRoles(['store_admin']));
        $zone = DeliveryZone::factory()->create(['is_active' => true]);

        $this->postJson("/api/v1/admin/delivery-zones/{$zone->id}/fees", ['currency' => 'YER', 'amount' => '1000'], self::ORIGIN)->assertCreated();
        $this->postJson("/api/v1/admin/delivery-zones/{$zone->id}/fees", ['currency' => 'YER', 'amount' => '2000', 'starts_at' => now()->addDay()->toIso8601String()], self::ORIGIN)->assertCreated();

        $this->getJson('/api/v1/delivery-zones')->assertJsonPath('data.0.fees.0.amount', '1000.00');
        Carbon::setTestNow(now()->addDays(2));
        $this->getJson('/api/v1/delivery-zones')->assertJsonPath('data.0.fees.0.amount', '2000.00');
        Carbon::setTestNow();

        $this->assertSame(2, DeliveryZoneFee::query()->count());
    }

    public function test_public_list_shows_active_zones_only(): void
    {
        DeliveryZone::factory()->create(['city' => 'عدن', 'area' => 'كريتر', 'is_active' => true]);
        DeliveryZone::factory()->create(['city' => 'تعز', 'area' => 'x', 'is_active' => false]);

        $this->getJson('/api/v1/delivery-zones')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.city', 'عدن');
    }

    public function test_only_delivery_zones_manage(): void
    {
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson('/api/v1/admin/delivery-zones', ['city' => 'x', 'area' => 'y'], self::ORIGIN)->assertForbidden();
    }
}
