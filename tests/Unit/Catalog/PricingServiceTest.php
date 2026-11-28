<?php

namespace Tests\Unit\Catalog;

use App\Support\Api\ApiException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Audit\Models\AuditLog;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductPrice;
use Modules\Catalog\Services\PricingService;
use Modules\Currency\Models\ExchangeRate;
use Tests\TestCase;

/** P09: PricingService is the only source of the effective price; the history is append-only. */
class PricingServiceTest extends TestCase
{
    use RefreshDatabase;

    private PricingService $pricing;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow('2026-12-01 10:00:00');

        $this->pricing = app(PricingService::class);
        $this->product = Product::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_no_price_means_not_sold_in_that_currency(): void
    {
        $this->assertNull($this->pricing->effectivePrice($this->product, 'YER'));

        try {
            $this->pricing->requirePrice($this->product, 'YER');
            $this->fail('Expected PRICE_NOT_AVAILABLE');
        } catch (ApiException $e) {
            $this->assertSame('PRICE_NOT_AVAILABLE', $e->errorCode);
            $this->assertSame(422, $e->status);
        }
    }

    public function test_other_currencies_are_the_yer_price_times_the_rate_rounded_to_whole_units(): void
    {
        $this->pricing->setPrice($this->product, 'YER', '15000');

        $this->assertSame('15000.00', $this->pricing->effectivePrice($this->product, 'YER')?->amount);
        // No rate in force: not sold in SAR (D-164).
        $this->assertNull($this->pricing->effectivePrice($this->product, 'SAR'));

        ExchangeRate::factory()->create(['to_currency' => 'SAR', 'rate' => '0.0067', 'valid_from' => now(), 'expires_at' => now()->addDays(30)]);
        $sar = $this->pricing->effectivePrice($this->product, 'SAR');
        $this->assertSame('101.00', $sar?->amount); // 100.5 → 101, half-up
        $this->assertNull($sar?->id); // computed, never saved
        $this->assertSame(1, ProductPrice::query()->count());

        $this->assertSame('99.00', PricingService::convert('14000', '0.007099', 2)); // 99.386 → 99
        $this->assertNull(PricingService::convert('50', '0.0067', 2)); // 0.335 → 0: not sold
    }

    public function test_a_price_in_another_currency_is_refused(): void
    {
        try {
            $this->pricing->setPrice($this->product, 'SAR', '100');
            $this->fail('Expected a validation error');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertArrayHasKey('currency', $e->errors);
        }
        $this->assertSame(0, ProductPrice::query()->count());
    }

    public function test_change_creates_a_new_row_and_keeps_the_old_one(): void
    {
        $old = $this->pricing->setPrice($this->product, 'YER', '15000');
        Carbon::setTestNow('2026-12-02 10:00:00');
        $new = $this->pricing->setPrice($this->product, 'YER', '16000');

        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(2, ProductPrice::query()->where('product_id', $this->product->id)->count());
        $this->assertSame('15000.00', ProductPrice::query()->find($old->id)?->amount);
        $this->assertSame('16000.00', $this->pricing->effectivePrice($this->product, 'YER')?->amount);
    }

    public function test_period_boundaries(): void
    {
        $this->pricing->setPrice($this->product, 'YER', '10000');
        $this->pricing->setPrice($this->product, 'YER', '12000', Carbon::parse('2026-12-05 00:00:00'));

        $this->assertSame('10000.00', $this->pricing->effectivePrice($this->product, 'YER', Carbon::parse('2026-12-04 23:59:59'))?->amount);
        $this->assertSame('12000.00', $this->pricing->effectivePrice($this->product, 'YER', Carbon::parse('2026-12-05 00:00:00'))?->amount);
        $this->assertNull($this->pricing->effectivePrice($this->product, 'YER', Carbon::parse('2026-12-01 09:59:59')));
        // A scheduled price is not in force yet.
        $this->assertSame('10000.00', $this->pricing->effectivePrice($this->product, 'YER')?->amount);
    }

    public function test_overlapping_start_is_rejected(): void
    {
        $at = Carbon::parse('2026-12-10 00:00:00');
        $this->pricing->setPrice($this->product, 'YER', '10000', $at);

        try {
            $this->pricing->setPrice($this->product, 'YER', '11000', $at);
            $this->fail('Expected a conflict');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->status);
        }

        $this->assertSame(1, ProductPrice::query()->count());
    }

    public function test_past_start_wrong_precision_and_inactive_currency_are_rejected(): void
    {
        foreach ([
            fn () => $this->pricing->setPrice($this->product, 'YER', '10', Carbon::parse('2026-11-30')),
            fn () => $this->pricing->setPrice($this->product, 'YER', '10.5'),
            fn () => $this->pricing->setPrice($this->product, 'YER', '0'),
            fn () => $this->pricing->setPrice($this->product, 'XXX', '10'),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected a validation error');
            } catch (ApiException $e) {
                $this->assertSame(422, $e->status);
            }
        }

        $this->assertSame(0, ProductPrice::query()->count());
    }

    public function test_price_change_is_audited_with_before_and_after(): void
    {
        $this->pricing->setPrice($this->product, 'YER', '10000');
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->pricing->setPrice($this->product, 'YER', '9000');

        $log = AuditLog::query()->where('action', 'products.price.created')->latest('id')->firstOrFail();

        $this->assertSame('10000.00', $log->old_values['amount']);
        $this->assertSame('9000.00', $log->new_values['amount']);
    }
}
