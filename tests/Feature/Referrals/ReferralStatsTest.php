<?php

namespace Tests\Feature\Referrals;

use App\Models\User;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PricingService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\CommissionRuleService;
use Modules\Referrals\Services\ReferralLinkService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\CatalogFixtures;

/** P12 batch 5: link stats, linked customers (counts only, D-35) and commission estimate (D-45). */
class ReferralStatsTest extends AuthTestCase
{
    use CatalogFixtures;

    private const UA = ['User-Agent' => 'Dart/3.14 (dart:io)'];

    private Product $product;

    private User $marketer;

    private ReferralLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->userWithRoles(['system_admin']);
        $this->product = Product::factory()->create(['status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        $this->actingAs($admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '9999');
        $this->giveStock($this->product);
        app(CommissionRuleService::class)->createVersion($this->product, Type::Percentage, null, '7.5', [], null, null, $admin);
        $this->app['auth']->forgetGuards();
        $this->travel(1)->seconds();

        $this->marketer = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $this->marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::factory()->create(['user_id' => $this->marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->link = app(ReferralLinkService::class)->linkFor($profile, $this->product);
    }

    private function visit(array $headers = self::UA): void
    {
        $token = $this->postJson('/api/v1/referrals/visitors')->json('data.visitor_token');
        $this->postJson('/api/v1/referrals/visits', [
            'link_code' => $this->link->short_code, 'product_id' => $this->product->public_id, 'visitor_token' => $token, 'source_platform' => 'whatsapp',
        ], $headers)->assertOk();
    }

    public function test_link_stats_count_qualified_clicks_only(): void
    {
        $this->visit();
        $this->visit();
        $this->visit(['User-Agent' => 'TelegramBot (like TwitterBot)']);

        $this->bearer($this->marketer)->getJson("/api/v1/referrals/links/{$this->link->public_id}/stats")
            ->assertOk()
            ->assertJsonPath('data.clicks', 2)
            ->assertJsonPath('data.requests', 3)
            ->assertJsonPath('data.bot_requests', 1)
            ->assertJsonPath('data.active_referrals', 2)
            ->assertJsonPath('data.daily.0.clicks', 2)
            ->assertJsonPath('data.sources.0', ['source' => 'whatsapp', 'clicks' => 2]);
    }

    public function test_linked_customers_are_counts_only(): void
    {
        $this->visit();

        $response = $this->bearer($this->marketer)->getJson('/api/v1/referrals/linked-customers')->assertOk()
            ->assertJsonPath('data', ['customers' => 1, 'clicks' => 1, 'orders' => 0, 'completed_orders' => 0]);
        $this->assertSame(['customers', 'clicks', 'orders', 'completed_orders'], array_keys($response->json('data')));
    }

    public function test_commission_estimate(): void
    {
        // 9999 × 7.5% = 749.925 → 750 per unit (YER, half-up) × 3
        $this->bearer($this->marketer)->postJson('/api/v1/referrals/commission-estimate', ['product_id' => $this->product->public_id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonPath('data.per_unit', ['amount' => '750', 'currency' => 'YER'])
            ->assertJsonPath('data.estimated_total', ['amount' => '2250', 'currency' => 'YER'])
            ->assertJsonPath('data.note', fn (string $n) => $n !== '');
    }

    public function test_stats_are_private_and_admin_can_see_them(): void
    {
        $other = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $other->id, 'status' => ResellerApplicationStatus::Approved]);
        ResellerProfile::factory()->create(['user_id' => $other->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);

        $this->bearer($other)->getJson("/api/v1/referrals/links/{$this->link->public_id}/stats")->assertNotFound();

        $this->actingAsStaff($this->userWithRoles(['system_admin']))
            ->getJson("/api/v1/admin/referral-links/{$this->link->public_id}/stats", ['Origin' => 'http://localhost:3000'])
            ->assertOk()->assertJsonPath('data.clicks', 0);
    }
}
