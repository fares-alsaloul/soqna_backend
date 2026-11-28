<?php

namespace Tests\Unit\Referrals;

use App\Models\User;
use App\Support\Api\ApiException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PricingService;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Models\ProductCommissionRule;
use Modules\Referrals\Services\CommissionRuleResolver;
use Modules\Referrals\Services\CommissionRuleService;
use Tests\TestCase;

/** P12 batch 2: commission rules (versions, pause, D-60) and the resolver (D-89, D-90, D-97 to D-99). */
class CommissionRuleResolverTest extends TestCase
{
    use RefreshDatabase;

    private CommissionRuleService $rules;

    private CommissionRuleResolver $resolver;

    private Product $product;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->rules = app(CommissionRuleService::class);
        $this->resolver = app(CommissionRuleResolver::class);
        $this->product = Product::factory()->create();
        $this->admin = User::factory()->create();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rates(): void
    {
        app(ExchangeRateService::class)->record('YER', 'SAR', '0.0067', 'x', null, now()->addDays(30));
        app(ExchangeRateService::class)->record('YER', 'USD', '0.0018', 'x', null, now()->addDays(30));
    }

    private function fixed(string $yer, array $manual = [], ?Carbon $ends = null): ProductCommissionRule
    {
        return $this->rules->createVersion($this->product, Type::Fixed, $yer, null, $manual, null, $ends, $this->admin);
    }

    private function assertApiError(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected HTTP {$status}");
        } catch (ApiException $e) {
            $this->assertSame($status, $e->status);
        }
    }

    public function test_fixed_commission_per_currency(): void
    {
        $this->rates();
        $this->fixed('500', ['SAR' => '4.00']);
        Carbon::setTestNow(now()->addMinute());

        $yer = $this->resolver->activeFor($this->product, 'YER');
        $this->assertSame(['500', 'base'], [$yer['unit_amount'], $yer['source']]);

        $sar = $this->resolver->activeFor($this->product, 'SAR');
        $this->assertSame(['4.00', 'manual'], [$sar['unit_amount'], $sar['source']]); // BR-024: manual wins

        $usd = $this->resolver->activeFor($this->product, 'USD');
        $this->assertSame(['0.90', 'converted', '0.001800000000'], [$usd['unit_amount'], $usd['source'], $usd['exchange_rate']]);
    }

    public function test_fixed_needs_manual_amount_or_rate_for_every_currency(): void
    {
        // D-60: no rates and no manual amounts.
        $this->assertApiError(422, fn () => $this->fixed('500'));
        $this->assertApiError(422, fn () => $this->fixed('500', ['SAR' => '4']));
        $this->fixed('500', ['SAR' => '4', 'USD' => '1']);
        $this->assertSame(1, ProductCommissionRule::query()->count());
    }

    public function test_no_rate_in_force_means_no_commission_in_that_currency(): void
    {
        $this->rates();
        $this->fixed('500');
        Carbon::setTestNow(now()->addDays(31)); // both rates expired

        $this->assertNull($this->resolver->activeFor($this->product, 'SAR'));
        $this->assertNotNull($this->resolver->activeFor($this->product, 'YER'));
    }

    public function test_percentage_uses_the_unified_price_in_the_order_currency(): void
    {
        // D-164: the SAR and USD prices come from YER and the rates: 15000 × 0.0067 = 100.5 → 101, 15000 × 0.0018 = 27.
        $this->rates();
        app(PricingService::class)->setPrice($this->product, 'YER', '15000');
        // Percentage needs no exchange rate (D-98).
        $this->rules->createVersion($this->product, Type::Percentage, null, '5.5', [], null, null, $this->admin);
        Carbon::setTestNow(now()->addMinute());

        $yer = $this->resolver->activeFor($this->product, 'YER');
        $this->assertSame(['825', 'percentage', '5.50'], [$yer['unit_amount'], $yer['source'], $yer['rate_percent']]);
        // 101 × 5.5% = 5.555 → 5.56 (half-up, D-99)
        $this->assertSame('5.56', $this->resolver->activeFor($this->product, 'SAR')['unit_amount']);
        // 27 × 5.5% = 1.485 → 1.49
        $this->assertSame('1.49', $this->resolver->activeFor($this->product, 'USD')['unit_amount']);
        // No rate in force: no price and no commission (the product is not sold in USD either).
        Carbon::setTestNow(now()->addDays(31));
        $this->assertNull($this->resolver->activeFor($this->product, 'USD'));
    }

    public function test_exactly_one_type_and_valid_values(): void
    {
        $this->assertApiError(422, fn () => $this->rules->createVersion($this->product, Type::Fixed, '500', '5', [], null, null, $this->admin));
        $this->assertApiError(422, fn () => $this->rules->createVersion($this->product, Type::Percentage, '500', '5', [], null, null, $this->admin));
        $this->assertApiError(422, fn () => $this->rules->createVersion($this->product, Type::Percentage, null, '0', [], null, null, $this->admin));
        $this->assertApiError(422, fn () => $this->rules->createVersion($this->product, Type::Percentage, null, '100.01', [], null, null, $this->admin));
        $this->assertApiError(422, fn () => $this->rules->createVersion($this->product, Type::Percentage, null, '5.555', [], null, null, $this->admin));
        $this->assertApiError(422, fn () => $this->rules->createVersion($this->product, Type::Fixed, '500.5', null, ['SAR' => '1', 'USD' => '1'], null, null, $this->admin));
        $this->assertApiError(422, fn () => $this->rules->createVersion($this->product, Type::Fixed, '500', null, ['SAR' => '1.999', 'USD' => '1'], null, null, $this->admin));
        $this->assertSame(0, ProductCommissionRule::query()->count());
    }

    public function test_editing_creates_a_new_version_and_keeps_history(): void
    {
        $first = $this->rules->createVersion($this->product, Type::Percentage, null, '5', [], null, null, $this->admin);
        Carbon::setTestNow(now()->addHour());
        $second = $this->rules->createVersion($this->product, Type::Percentage, null, '7', [], null, null, $this->admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '1000');
        Carbon::setTestNow(now()->addMinute());

        $this->assertSame([1, 2], [$first->version, $second->version]);
        $this->assertNotNull($first->refresh()->superseded_at);
        $this->assertSame('5.00', $first->rate_percent, 'old version unchanged');
        $this->assertSame($second->id, $this->resolver->ruleAt($this->product)?->id);
        // At a moment between the two versions, the first one was in force.
        $this->assertSame($first->id, $this->resolver->ruleAt($this->product, Carbon::parse('2026-12-01 10:30:00'))?->id);
        $this->assertSame(1, ProductCommissionRule::query()->whereNull('superseded_at')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'commission_rules.version_created']);
    }

    public function test_pause_and_resume(): void
    {
        $rule = $this->rules->createVersion($this->product, Type::Percentage, null, '5', [], null, null, $this->admin);
        Carbon::setTestNow(now()->addMinute());

        $this->rules->pause($rule, $this->admin);
        $this->assertNull($this->resolver->ruleAt($this->product));
        $this->assertApiError(409, fn () => $this->rules->pause($rule->refresh(), $this->admin));

        $this->rules->resume($rule->refresh(), $this->admin);
        $this->assertNotNull($this->resolver->ruleAt($this->product));
        $this->assertDatabaseHas('audit_logs', ['action' => 'commission_rules.paused']);
    }

    public function test_display_period_limits_the_rule(): void
    {
        $this->rules->createVersion($this->product, Type::Percentage, null, '5', [], Carbon::parse('2026-12-05'), Carbon::parse('2026-12-10'), $this->admin);

        $this->assertNull($this->resolver->ruleAt($this->product));
        $this->assertNotNull($this->resolver->ruleAt($this->product, Carbon::parse('2026-12-06')));
        $this->assertNull($this->resolver->ruleAt($this->product, Carbon::parse('2026-12-10')));
    }

    public function test_preview_shows_each_currency_source(): void
    {
        app(ExchangeRateService::class)->record('YER', 'SAR', '0.0067', 'x', null, now()->addDays(30));

        $rows = collect($this->rules->previewFixed('500', ['USD' => '1.50']))->keyBy('currency');

        $this->assertSame(['500', 'base'], [$rows['YER']['amount'], $rows['YER']['source']]);
        $this->assertSame(['3.35', 'converted'], [$rows['SAR']['amount'], $rows['SAR']['source']]);
        $this->assertSame(['1.50', 'manual'], [$rows['USD']['amount'], $rows['USD']['source']]);
    }
}
