<?php

namespace Tests\Unit\Currency;

use App\Models\User;
use App\Support\Api\ApiException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Audit\Models\AuditLog;
use Modules\Currency\Models\ExchangeRate;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Settings\Services\StoreSettings;
use Tests\TestCase;

/** P12 batch 1: documented exchange rates, append-only, no conversion without a rate in force (BR-124). */
class ExchangeRateServiceTest extends TestCase
{
    use RefreshDatabase;

    private ExchangeRateService $rates;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->rates = app(ExchangeRateService::class);
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    public function test_no_rate_means_no_conversion(): void
    {
        $this->assertNull($this->rates->rateAt('YER', 'SAR'));
        $this->assertNull($this->rates->convert('1000', 'YER', 'SAR'));
        $this->assertSame(['amount' => '1000', 'rate' => null, 'rate_id' => null], $this->rates->convert('1000', 'YER', 'YER'));
    }

    public function test_rate_in_force_between_start_and_expiry(): void
    {
        $this->rates->record('YER', 'SAR', '0.0067', 'البنك المركزي', null, now()->addDays(7));

        $this->assertNotNull($this->rates->rateAt('YER', 'SAR'));
        $this->assertNull($this->rates->rateAt('YER', 'SAR', now()->subSecond()));
        $this->assertNull($this->rates->rateAt('YER', 'SAR', now()->addDays(7)), 'expired at expires_at');
        // Direction matters.
        $this->assertNull($this->rates->rateAt('SAR', 'YER'));
    }

    public function test_conversion_rounds_half_up_to_target_decimals(): void
    {
        $this->rates->record('YER', 'SAR', '0.0067', 'x', null, now()->addDays(7));
        $this->rates->record('SAR', 'YER', '149.5', 'x', null, now()->addDays(7));

        $this->assertSame('3.35', $this->rates->convert('500', 'YER', 'SAR')['amount']);      // 3.35
        $this->assertSame('0.01', $this->rates->convert('1', 'YER', 'SAR')['amount']);        // 0.0067 → 0.01
        $this->assertSame('150', $this->rates->convert('1.00', 'SAR', 'YER')['amount']);      // 149.5 → 150
        $this->assertSame('149', $this->rates->convert('0.996', 'SAR', 'YER')['amount']);     // 148.902 → 149
        $this->assertSame('2.35', ExchangeRateService::round('2.345', 2));
        $this->assertSame('2.34', ExchangeRateService::round('2.3449999', 2));
    }

    public function test_newer_rate_wins_and_history_is_kept(): void
    {
        $old = $this->rates->record('YER', 'USD', '0.0018', 'a', null, now()->addDays(30));
        $new = $this->rates->record('YER', 'USD', '0.0019', 'b', now()->addDay(), now()->addDays(30));

        $this->assertSame($old->id, $this->rates->rateAt('YER', 'USD')?->id);
        $this->assertSame($new->id, $this->rates->rateAt('YER', 'USD', now()->addDays(2))?->id);
        $this->assertSame('0.001800000000', ExchangeRate::query()->find($old->id)?->rate);
        $this->assertSame(2, ExchangeRate::query()->count());
    }

    public function test_invalid_rates_are_rejected(): void
    {
        $this->assertApiError(422, fn () => $this->rates->record('YER', 'YER', '1', 'x', null, now()->addDay()));
        $this->assertApiError(422, fn () => $this->rates->record('YER', 'EUR', '1', 'x', null, now()->addDay()));
        $this->assertApiError(422, fn () => $this->rates->record('YER', 'SAR', '0', 'x', null, now()->addDay()));
        // 13 decimal places: one more than the 12 allowed since D-163.
        $this->assertApiError(422, fn () => $this->rates->record('YER', 'SAR', '0.0000000000001', 'x', null, now()->addDay()));
        $this->assertApiError(422, fn () => $this->rates->record('YER', 'SAR', '0.0067', 'x', now()->subHour(), now()->addDay()));
        $this->assertApiError(422, fn () => $this->rates->record('YER', 'SAR', '0.0067', 'x', null, now()));

        $this->rates->record('YER', 'SAR', '0.0067', 'x', now()->addHour(), now()->addDay());
        $this->assertApiError(409, fn () => $this->rates->record('YER', 'SAR', '0.0068', 'y', now()->addHour(), now()->addDays(2)));
        $this->assertSame(1, ExchangeRate::query()->count());
    }

    public function test_each_rate_is_audited(): void
    {
        $this->rates->record('YER', 'SAR', '0.0067', 'البنك المركزي', null, now()->addDays(7));

        $log = AuditLog::query()->where('action', 'exchange_rates.created')->firstOrFail();
        $this->assertSame('YER->SAR', $log->new_values['pair']);
        $this->assertSame('البنك المركزي', $log->new_values['source']);
    }

    public function test_approved_affiliate_settings_are_seeded(): void
    {
        $settings = app(StoreSettings::class);

        $this->assertSame(30, $settings->int('referrals.validity_days'));
        $this->assertSame('last_click', $settings->string('referrals.multi_reseller_policy'));
        $this->assertSame(30, $settings->int('referrals.click_dedup_minutes'));
        $this->assertSame(60, $settings->int('referrals.click_rate_limit_per_minute'));
        $this->assertSame(10, $settings->int('referrals.code_attempts_per_hour'));
        $this->assertSame(7, $settings->int('commissions.return_period_days'));
        // Values that are still open stay NULL.
        $this->assertNull($settings->raw('payouts.rules'));
    }
}
