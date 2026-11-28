<?php

namespace Tests\Feature\Referrals;

use Modules\Catalog\Models\Product;
use Modules\Referrals\Models\ProductCommissionRule;
use Tests\Feature\Auth\AuthTestCase;

/** P12 batch 2: commission rules admin API (commission_rules.view / commission_rules.manage). */
class AdminCommissionRuleTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    public function test_admin_creates_versions_pauses_and_lists(): void
    {
        $product = Product::factory()->create();
        $this->actingAsStaff($this->userWithRoles(['system_admin']));

        $id = $this->postJson('/api/v1/admin/commission-rules', [
            'product_id' => $product->public_id, 'commission_type' => 'percentage', 'rate_percent' => '5',
        ], self::ORIGIN)->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.rate_percent', '5.00')->json('data.id');

        $this->postJson('/api/v1/admin/commission-rules', [
            'product_id' => $product->public_id, 'commission_type' => 'fixed', 'base_amount_yer' => '500',
            'manual_amounts' => [['currency' => 'SAR', 'amount' => '4'], ['currency' => 'USD', 'amount' => '1']],
        ], self::ORIGIN)->assertCreated()->assertJsonPath('data.version', 2)->assertJsonPath('data.manual_amounts.0.currency', 'SAR');

        // The old version cannot be paused; the current one can.
        $this->postJson("/api/v1/admin/commission-rules/{$id}/pause", [], self::ORIGIN)->assertConflict();
        $current = ProductCommissionRule::query()->whereNull('superseded_at')->value('id');
        $this->postJson("/api/v1/admin/commission-rules/{$current}/pause", [], self::ORIGIN)->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson("/api/v1/admin/commission-rules/{$current}/resume", [], self::ORIGIN)->assertOk()->assertJsonPath('data.is_active', true);

        $this->getJson("/api/v1/admin/commission-rules?product_id={$product->public_id}", self::ORIGIN)->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/admin/commission-rules?current_only=1', self::ORIGIN)->assertJsonPath('meta.total', 1);
    }

    public function test_preview_endpoint(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));

        $this->postJson('/api/v1/admin/commission-rules/preview', ['base_amount_yer' => '500'], self::ORIGIN)
            ->assertOk()->assertJsonFragment(['currency' => 'SAR', 'source' => 'unavailable']);
    }

    public function test_finance_staff_views_but_cannot_change(): void
    {
        $product = Product::factory()->create();
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));

        $this->getJson('/api/v1/admin/commission-rules', self::ORIGIN)->assertOk();
        $this->postJson('/api/v1/admin/commission-rules', ['product_id' => $product->public_id, 'commission_type' => 'percentage', 'rate_percent' => '5'], self::ORIGIN)
            ->assertForbidden();
    }

    public function test_marketers_and_product_managers_have_no_access(): void
    {
        $product = Product::factory()->create();

        $this->bearer($this->userWithRoles(['customer', 'reseller']))
            ->postJson('/api/v1/admin/commission-rules', ['product_id' => $product->public_id, 'commission_type' => 'percentage', 'rate_percent' => '50'])
            ->assertForbidden();

        $this->actingAsStaff($this->userWithRoles(['products_manager']));
        $this->getJson('/api/v1/admin/commission-rules', self::ORIGIN)->assertForbidden();
        $this->assertSame(0, ProductCommissionRule::query()->count());
    }
}
