<?php

namespace Tests\Feature\Referrals;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PricingService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Enums\ReferralAttributionStatus as Status;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Referrals\Models\ReferralClick;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Models\ReferralVisitor;
use Modules\Referrals\Services\AttributionService;
use Modules\Referrals\Services\CommissionRuleService;
use Modules\Referrals\Services\ReferralLinkService;
use Modules\Referrals\Services\VisitorService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\CatalogFixtures;

/** P12 batch 4: visitors, qualifying clicks and attribution (D-13, D-18, D-55, D-93, D-94). */
class AttributionTest extends AuthTestCase
{
    use CatalogFixtures;

    private const UA = ['User-Agent' => 'Dart/3.14 (dart:io)'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->admin = $this->userWithRoles(['system_admin']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(): Product
    {
        $p = Product::factory()->create(['status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        $this->actingAs($this->admin);
        app(PricingService::class)->setPrice($p, 'YER', '10000');
        $this->giveStock($p);
        app(CommissionRuleService::class)->createVersion($p, Type::Percentage, null, '10', [], null, null, $this->admin);
        $this->app['auth']->forgetGuards();
        Carbon::setTestNow(now()->addSecond());

        return $p;
    }

    /** @return array{0: User, 1: ReferralLink} */
    private function marketerLink(Product $product): array
    {
        $user = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $user->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::factory()->create(['user_id' => $user->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);

        return [$user, app(ReferralLinkService::class)->linkFor($profile, $product)];
    }

    private function token(): string
    {
        return $this->postJson('/api/v1/referrals/visitors')->assertCreated()->json('data.visitor_token');
    }

    private function visit(ReferralLink $link, Product $product, ?string $token, array $headers = self::UA, bool $byToken = false): TestResponse
    {
        return $this->postJson('/api/v1/referrals/visits', array_filter([
            'link_code' => $byToken ? $link->token : $link->short_code,
            'product_id' => $product->public_id,
            'visitor_token' => $token,
        ]), $headers)->assertOk();
    }

    private function visitor(string $token): ReferralVisitor
    {
        return ReferralVisitor::query()->where('token_hash', VisitorService::hash($token))->firstOrFail();
    }

    private function current(Product $product, string $token): ?ReferralAttribution
    {
        return app(AttributionService::class)->current($product, null, $this->visitor($token));
    }

    public function test_visitor_token_is_stored_only_as_a_hash(): void
    {
        $token = $this->token();

        $this->assertGreaterThanOrEqual(40, strlen($token));
        $this->assertNull(ReferralVisitor::query()->where('token_hash', $token)->first());
        $this->assertNotNull(ReferralVisitor::query()->where('token_hash', hash('sha256', $token))->first());
    }

    public function test_a_qualifying_visit_creates_an_attribution_for_30_days(): void
    {
        $product = $this->product();
        [, $link] = $this->marketerLink($product);
        $token = $this->token();

        $this->visit($link, $product, $token);

        $attribution = $this->current($product, $token);
        $this->assertNotNull($attribution);
        $this->assertSame($link->id, $attribution->referral_link_id);
        $this->assertSame(now()->addDays(30)->toDateTimeString(), $attribution->expires_at?->toDateTimeString());
        $this->assertSame(1, $link->refresh()->clicks_count);
        $this->assertTrue((bool) ReferralClick::query()->value('is_qualified'));
    }

    public function test_the_period_restarts_with_each_qualifying_click_and_ends_after_it(): void
    {
        $product = $this->product();
        [, $link] = $this->marketerLink($product);
        $token = $this->token();
        $this->visit($link, $product, $token);

        Carbon::setTestNow(now()->addDays(20));
        $this->visit($link, $product, $token, byToken: true);
        $this->assertSame(now()->addDays(30)->toDateTimeString(), $this->current($product, $token)?->expires_at?->toDateTimeString());
        $this->assertSame(1, ReferralAttribution::query()->count(), 'same link renews, no new row');

        Carbon::setTestNow(now()->addDays(30));
        $this->assertNull($this->current($product, $token));
        $this->assertSame(Status::Expired, ReferralAttribution::query()->value('status'));
    }

    public function test_last_qualifying_click_wins_per_product(): void
    {
        $product = $this->product();
        $other = $this->product();
        [, $linkA] = $this->marketerLink($product);
        [, $linkB] = $this->marketerLink($product);
        [, $linkOther] = $this->marketerLink($other);
        $token = $this->token();

        $this->visit($linkA, $product, $token);
        $this->visit($linkOther, $other, $token);
        Carbon::setTestNow(now()->addHour());
        $this->visit($linkB, $product, $token);

        $this->assertSame($linkB->id, $this->current($product, $token)?->referral_link_id);
        $this->assertSame(Status::Replaced, ReferralAttribution::query()->where('referral_link_id', $linkA->id)->value('status'));
        // Another product's attribution is not touched.
        $this->assertSame($linkOther->id, $this->current($other, $token)?->referral_link_id);
    }

    public function test_bots_previews_and_duplicates_do_not_qualify(): void
    {
        $product = $this->product();
        [, $link] = $this->marketerLink($product);
        $token = $this->token();

        $this->visit($link, $product, $token, ['User-Agent' => 'WhatsApp/2.23.20.0 A']);
        $this->visit($link, $product, $token, ['User-Agent' => 'facebookexternalhit/1.1']);
        $this->assertNull($this->current($product, $token));

        $this->visit($link, $product, $token);
        Carbon::setTestNow(now()->addMinutes(10));
        $this->visit($link, $product, $token);

        $this->assertSame(1, $link->refresh()->clicks_count);
        $this->assertSame(4, ReferralClick::query()->count(), 'every request is logged');
        $this->assertSame(2, ReferralClick::query()->where('is_bot', true)->count());
        $this->assertSame(1, ReferralClick::query()->where('is_duplicate', true)->count());
    }

    public function test_wrong_product_disabled_link_and_suspended_marketer_do_not_qualify(): void
    {
        $product = $this->product();
        $other = $this->product();
        [$marketer, $link] = $this->marketerLink($product);
        $token = $this->token();

        $this->visit($link, $other, $token);
        $this->assertNull($this->current($other, $token));

        app(ReferralLinkService::class)->disable($link, 'reseller', $marketer);
        $this->visit($link, $product, $token);
        $this->assertNull($this->current($product, $token));

        app(ReferralLinkService::class)->enable($link->refresh(), 'reseller', $marketer);
        ResellerProfile::query()->where('user_id', $marketer->id)->update(['status' => 'suspended', 'suspension_reason' => 'x', 'suspended_at' => now()]);
        $this->visit($link, $product, $token);
        $this->assertNull($this->current($product, $token));
        $this->assertSame(0, ReferralClick::query()->where('is_qualified', true)->count());
    }

    public function test_disabling_or_suspending_keeps_earlier_attributions_and_reactivation_restores(): void
    {
        $product = $this->product();
        [$marketer, $link] = $this->marketerLink($product);
        $token = $this->token();
        $this->visit($link, $product, $token);

        app(ReferralLinkService::class)->disable($link, 'reseller', $marketer);
        $this->assertNotNull($this->current($product, $token), 'D-55 (1): earlier attributions stay valid');

        ResellerProfile::query()->where('user_id', $marketer->id)->update(['status' => 'suspended', 'suspension_reason' => 'x', 'suspended_at' => now()]);
        ResellerProfile::query()->where('user_id', $marketer->id)->update(['status' => 'active', 'suspension_reason' => null, 'suspended_at' => null]);
        $this->assertNotNull($this->current($product, $token), 'D-93: still within its period after reactivation');
    }

    public function test_self_referral_is_never_attributed(): void
    {
        $product = $this->product();
        [$marketer, $link] = $this->marketerLink($product);
        $token = $this->token();

        $this->bearer($marketer)->postJson('/api/v1/referrals/visits', ['link_code' => $link->short_code, 'product_id' => $product->public_id, 'visitor_token' => $token], self::UA)->assertOk();
        $this->assertNull(app(AttributionService::class)->current($product, $marketer, null));

        $this->bearer($marketer)->postJson('/api/v1/referrals/redeem-code', ['code' => $link->short_code])->assertUnprocessable()
            ->assertJsonPath('code', 'SELF_REFERRAL_NOT_ALLOWED');
    }

    public function test_typed_code_attributes_but_never_moves_an_existing_attribution(): void
    {
        $product = $this->product();
        [, $linkA] = $this->marketerLink($product);
        [, $linkB] = $this->marketerLink($product);

        $fresh = $this->token();
        $this->postJson('/api/v1/referrals/redeem-code', ['code' => strtolower($linkA->short_code), 'visitor_token' => $fresh], self::UA)
            ->assertOk()->assertJsonPath('data.product_id', $product->public_id);
        $this->assertSame($linkA->id, $this->current($product, $fresh)?->referral_link_id);

        $this->postJson('/api/v1/referrals/redeem-code', ['code' => $linkB->short_code, 'visitor_token' => $fresh], self::UA)->assertOk();
        $this->assertSame($linkA->id, $this->current($product, $fresh)?->referral_link_id, 'D-94: a code does not move it');
    }

    public function test_wrong_codes_are_limited_per_hour(): void
    {
        $token = $this->token();

        foreach (range(1, 10) as $i) {
            $this->postJson('/api/v1/referrals/redeem-code', ['code' => 'SQ-ZZZZZ', 'visitor_token' => $token], self::UA)
                ->assertUnprocessable()->assertJsonPath('code', 'REFERRAL_CODE_INVALID');
        }
        $this->postJson('/api/v1/referrals/redeem-code', ['code' => 'SQ-ZZZZZ', 'visitor_token' => $token], self::UA)
            ->assertStatus(429)->assertJsonPath('code', 'REFERRAL_CODE_ATTEMPTS_EXCEEDED');

        Carbon::setTestNow(now()->addHour()->addMinute());
        $this->postJson('/api/v1/referrals/redeem-code', ['code' => 'SQ-ZZZZZ', 'visitor_token' => $token], self::UA)->assertUnprocessable();
    }

    public function test_install_referrer_restores_the_referral(): void
    {
        $product = $this->product();
        [, $link] = $this->marketerLink($product);
        $token = $this->token();

        $this->postJson('/api/v1/referrals/install-referrer', [
            'referrer' => 'utm_source=souqna&r='.$link->short_code, 'visitor_token' => $token,
        ], self::UA)->assertOk()->assertJsonPath('data.product_slug', $product->slug);

        $this->assertSame($link->id, $this->current($product, $token)?->referral_link_id);
        $this->assertSame('install_referrer', ReferralClick::query()->value('event_type')->value);
    }

    public function test_registration_links_the_visitor_and_its_attributions(): void
    {
        $product = $this->product();
        [, $link] = $this->marketerLink($product);
        $token = $this->token();
        $this->visit($link, $product, $token);

        config(['souqna.otp.fixed_code' => '123456']);
        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => '779000111'])->assertOk();
        $this->postJson('/api/v1/auth/register', [
            'name' => 'عميل', 'phone' => '779000111', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
            'otp' => '123456', 'visitor_token' => $token,
        ])->assertOk();

        $user = User::query()->where('phone', '+967779000111')->firstOrFail();
        $this->assertSame($user->id, $this->visitor($token)->user_id);
        $this->assertSame($link->id, app(AttributionService::class)->current($product, $user, null)?->referral_link_id);
        $this->assertTrue(Hash::check('secret-pass-1', $user->password));
    }

    public function test_responses_do_not_reveal_whether_a_click_qualified(): void
    {
        $product = $this->product();
        [, $link] = $this->marketerLink($product);
        $token = $this->token();

        $bot = $this->visit($link, $product, $token, ['User-Agent' => 'Googlebot'])->json();
        $real = $this->visit($link, $product, $token)->json();
        $unknown = $this->postJson('/api/v1/referrals/visits', ['link_code' => 'SQ-NOPE2', 'product_id' => $product->public_id, 'visitor_token' => $token], self::UA)->assertOk()->json();

        $this->assertSame(array_keys($bot['data']), array_keys($real['data']));
        $this->assertSame(array_keys($real['data']), array_keys($unknown['data']));
    }
}
