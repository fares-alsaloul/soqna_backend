<?php

namespace Tests\Feature\Referrals;

use App\Models\User;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\CommissionRuleService;
use Modules\Referrals\Services\ShortCodeGenerator;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\CatalogFixtures;

/** P12 batch 3: products to promote and referral links (D-04, D-12, D-39, D-67, D-80). */
class MarketerLinksTest extends AuthTestCase
{
    use CatalogFixtures;

    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRoles(['system_admin']);
        config(['souqna.referrals.share_base_url' => 'https://souqna.test']);
    }

    private function marketer(): User
    {
        $user = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $user->id, 'status' => ResellerApplicationStatus::Approved]);
        ResellerProfile::factory()->create(['user_id' => $user->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);

        return $user;
    }

    private function product(bool $marketable = true, ?string $rate = '10', int $stock = 10): Product
    {
        $p = Product::factory()->create(['status' => ProductStatus::Active, 'is_marketable' => $marketable, 'category_id' => Category::factory()->create()->id]);
        if ($stock > 0) {
            $this->giveStock($p, $stock);
        }
        ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'ar', 'name' => 'قدر', 'short_description' => null]);
        $this->actingAs($this->admin);
        app(PricingService::class)->setPrice($p, 'YER', '15000');
        if ($rate !== null) {
            app(CommissionRuleService::class)->createVersion($p, Type::Percentage, null, $rate, [], null, null, $this->admin);
        }
        $this->travel(1)->seconds();
        $this->app['auth']->forgetGuards();

        return $p;
    }

    public function test_marketer_sees_products_with_unified_price_and_commission(): void
    {
        $promoted = $this->product();
        $this->product(marketable: false);
        $this->product(rate: null);
        $this->product(stock: 0); // D-164: nothing in stock, so hidden from marketers too

        $this->bearer($this->marketer())->getJson('/api/v1/referrals/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.id', $promoted->public_id)
            ->assertJsonPath('data.0.product.price', ['amount' => '15000', 'currency' => 'YER'])
            ->assertJsonPath('data.0.commission.type', 'percentage')
            ->assertJsonPath('data.0.commission.rate_percent', '10.00')
            ->assertJsonPath('data.0.commission.amount_per_unit', ['amount' => '1500', 'currency' => 'YER'])
            ->assertJsonPath('data.0.link_id', null);
    }

    public function test_creating_a_link_is_idempotent(): void
    {
        $product = $this->product();
        $marketer = $this->marketer();

        $first = $this->bearer($marketer)->postJson('/api/v1/referrals/links', ['product_id' => $product->public_id, 'price' => '1'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.url', fn (string $url) => str_starts_with($url, "https://souqna.test/p/{$product->slug}?r=SQ-"))
            ->assertJsonPath('data.share_text', fn (string $t) => str_contains($t, '15000 YER'));

        $this->bearer($marketer)->postJson('/api/v1/referrals/links', ['product_id' => $product->public_id])
            ->assertOk()->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertSame(1, ReferralLink::query()->count());
        $link = ReferralLink::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^SQ-['.ShortCodeGenerator::ALPHABET.']{5}$/', $link->short_code);
        $this->assertGreaterThanOrEqual(40, strlen($link->token));
        // The internal token is never shown.
        $this->assertStringNotContainsString($link->token, (string) $first->getContent());

        $this->bearer($marketer)->getJson('/api/v1/referrals/products')->assertJsonPath('data.0.link_id', $link->public_id);
    }

    public function test_no_link_without_a_commission_in_force(): void
    {
        $noRule = $this->product(rate: null);
        $notMarketable = $this->product(marketable: false);
        $marketer = $this->marketer();

        $this->bearer($marketer)->postJson('/api/v1/referrals/links', ['product_id' => $noRule->public_id])
            ->assertUnprocessable()->assertJsonPath('code', 'COMMISSION_NOT_ACTIVE');
        $this->bearer($marketer)->postJson('/api/v1/referrals/links', ['product_id' => $notMarketable->public_id])
            ->assertUnprocessable()->assertJsonPath('code', 'COMMISSION_NOT_ACTIVE');
    }

    public function test_marketer_disables_and_enables_own_link_but_not_an_admin_disabled_one(): void
    {
        $product = $this->product();
        $marketer = $this->marketer();
        $id = $this->bearer($marketer)->postJson('/api/v1/referrals/links', ['product_id' => $product->public_id])->json('data.id');

        $this->bearer($marketer)->postJson("/api/v1/referrals/links/{$id}/disable")->assertOk()->assertJsonPath('data.disabled_by_type', 'reseller');
        $this->bearer($marketer)->postJson("/api/v1/referrals/links/{$id}/disable")->assertConflict();
        $this->bearer($marketer)->postJson("/api/v1/referrals/links/{$id}/enable")->assertOk()->assertJsonPath('data.status', 'active');

        // D-67: the administration disables it; the marketer cannot re-enable it.
        $this->actingAsStaff($this->admin)->postJson("/api/v1/admin/referral-links/{$id}/disable", ['reason' => 'محتوى مضلل'], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.disabled_by_type', 'admin');
        $this->app['auth']->forgetGuards();
        $this->bearer($marketer)->postJson("/api/v1/referrals/links/{$id}/enable")
            ->assertForbidden()->assertJsonPath('code', 'REFERRAL_LINK_DISABLED_BY_ADMIN');

        $this->actingAsStaff($this->admin)->postJson("/api/v1/admin/referral-links/{$id}/enable", [], self::ORIGIN)->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'referral_links.disabled']);
    }

    public function test_marketer_cannot_see_another_marketers_link(): void
    {
        $product = $this->product();
        $a = $this->marketer();
        $b = $this->marketer();
        $id = $this->bearer($a)->postJson('/api/v1/referrals/links', ['product_id' => $product->public_id])->json('data.id');

        $this->bearer($b)->getJson("/api/v1/referrals/links/{$id}")->assertNotFound();
        $this->bearer($b)->postJson("/api/v1/referrals/links/{$id}/disable")->assertNotFound();
        $this->bearer($b)->getJson('/api/v1/referrals/links')->assertJsonCount(0, 'data');
        $this->bearer($a)->getJson('/api/v1/referrals/links')->assertJsonCount(1, 'data');
    }

    public function test_customers_and_suspended_marketers_are_not_eligible(): void
    {
        $this->product();

        $this->bearer($this->customer())->getJson('/api/v1/referrals/links')->assertForbidden()->assertJsonPath('code', 'RESELLER_NOT_ELIGIBLE');
        $this->bearer($this->customer())->postJson('/api/v1/referrals/links', [])->assertForbidden();

        $suspended = $this->marketer();
        ResellerProfile::query()->where('user_id', $suspended->id)->update(['status' => 'suspended', 'suspension_reason' => 'x', 'suspended_at' => now()]);
        $this->bearer($suspended)->getJson('/api/v1/referrals/products')->assertForbidden();
    }

    public function test_admin_lists_and_filters_links(): void
    {
        $product = $this->product();
        $marketer = $this->marketer();
        $this->bearer($marketer)->postJson('/api/v1/referrals/links', ['product_id' => $product->public_id])->assertCreated();
        $code = ReferralLink::query()->value('short_code');

        $this->actingAsStaff($this->admin)->getJson('/api/v1/admin/referral-links', self::ORIGIN)->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/admin/referral-links?q='.strtolower((string) $code), self::ORIGIN)->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/referral-links?reseller_id={$marketer->public_id}", self::ORIGIN)->assertJsonCount(1, 'data');

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->getJson('/api/v1/admin/referral-links', self::ORIGIN)->assertForbidden();
    }

    public function test_short_code_normalisation(): void
    {
        $this->assertSame('SQ-7KD4P', ShortCodeGenerator::normalize(' sq-7kd4p '));
        $this->assertSame('SQ-7KD4P', ShortCodeGenerator::normalize('7kd4p'));
        $this->assertStringNotContainsString('0', ShortCodeGenerator::ALPHABET);
        $this->assertStringNotContainsString('O', ShortCodeGenerator::ALPHABET);
        $this->assertStringNotContainsString('I', ShortCodeGenerator::ALPHABET);
        $this->assertStringNotContainsString('L', ShortCodeGenerator::ALPHABET);
    }
}
