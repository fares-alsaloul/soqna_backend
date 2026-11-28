<?php

namespace Tests\Feature\Currency;

use Illuminate\Support\Facades\DB;
use Modules\Currency\Models\ExchangeRate;
use Modules\Currency\Services\ExchangeRateService;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Exchange rates in the admin panel (exchange_rates.manage). Since D-163 staff enter one base rate per currency
 * against YER and every pair is computed; manual pair entry is stopped and old rows stay as history.
 */
class AdminExchangeRateTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    /** @param  array<string, mixed>  $extra */
    private function base(string $currency, string $value, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/admin/base-exchange-rates', [
            'currency' => $currency,
            'yer_per_unit' => $value,
            'source' => 'نشرة صرّاف',
            'expires_at' => now()->addDays(10)->toIso8601String(),
            ...$extra,
        ], self::ORIGIN);
    }

    /** @return array<string, string> "FROM->TO" => rate in force now */
    private function inForce(): array
    {
        $out = [];
        foreach ($this->getJson('/api/v1/admin/exchange-rates/current', self::ORIGIN)->assertOk()->json('data') as $row) {
            if ($row['rate'] !== null) {
                $out["{$row['from_currency']}->{$row['to_currency']}"] = $row['rate']['rate'];
            }
        }
        ksort($out);

        return $out;
    }

    public function test_two_base_rates_give_all_six_pairs(): void
    {
        $staff = $this->userWithRoles(['finance_staff']);
        $this->actingAsStaff($staff);

        $this->base('USD', '1600')->assertCreated()->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.created_by_name', $staff->name)
            ->assertJsonCount(2, 'data.pairs'); // no SAR base yet: only USD↔YER
        $this->base('SAR', '400')->assertCreated()->assertJsonCount(4, 'data.pairs');

        $this->assertSame([
            'SAR->USD' => '0.250000000000',
            'SAR->YER' => '400.000000000000',
            'USD->SAR' => '4.000000000000',
            'USD->YER' => '1600.000000000000',
            'YER->SAR' => '0.002500000000',
            'YER->USD' => '0.000625000000',
        ], $this->inForce());
        $this->assertSame(6, ExchangeRate::query()->where('origin', 'derived')->count());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'base_exchange_rates.created')->exists());

        // The rest of the system converts with the computed pairs.
        $this->assertSame('625.00', app(ExchangeRateService::class)->convert('1000000', 'YER', 'USD')['amount']);
        $this->assertSame('2500.00', app(ExchangeRateService::class)->convert('1000000', 'YER', 'SAR')['amount']);
    }

    public function test_changing_one_base_recomputes_only_its_pairs(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));
        $this->base('USD', '1600')->assertCreated();
        $this->base('SAR', '400')->assertCreated();
        $this->travel(2)->seconds();

        $this->base('USD', '1700')->assertCreated();

        $rates = $this->inForce();
        $this->assertSame('1700.000000000000', $rates['USD->YER']);
        $this->assertSame('4.250000000000', $rates['USD->SAR']);
        $this->assertSame('400.000000000000', $rates['SAR->YER']); // untouched
        // The old USD pairs stay as history; nothing is edited.
        $this->assertSame(2, ExchangeRate::query()->where('from_currency', 'USD')->where('to_currency', 'YER')->count());
    }

    public function test_preview_shows_every_pair_and_saves_nothing(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));
        $this->base('SAR', '400')->assertCreated();
        $this->travel(2)->seconds();

        $preview = $this->postJson('/api/v1/admin/base-exchange-rates/preview', [
            'currency' => 'SAR', 'yer_per_unit' => '500', 'expires_at' => now()->addDays(3)->toIso8601String(),
        ], self::ORIGIN)->assertOk();

        $preview->assertJsonPath('data.current_yer_per_unit', '400.000000000000')
            ->assertJsonPath('data.change_percent', '25.00')
            ->assertJsonPath('data.warnings.0.code', 'large_change')
            ->assertJsonPath('data.warnings.1.code', 'no_base') // USD has no base: its pairs are not computed
            ->assertJsonCount(2, 'data.pairs');
        $this->assertSame('0.002000000000', collect($preview->json('data.pairs'))->firstWhere('from_currency', 'YER')['rate']);
        $this->assertSame(1, DB::table('base_exchange_rates')->count());
    }

    public function test_a_cross_pair_ends_with_the_earlier_base(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));
        $this->base('USD', '1600', ['expires_at' => now()->addDays(2)->toIso8601String()])->assertCreated();
        $this->base('SAR', '400', ['expires_at' => now()->addDays(10)->toIso8601String()])->assertCreated();

        $this->travel(3)->days();

        // USD expired: no USD pair is used, SAR↔YER still is (BR-124).
        $this->assertSame(['SAR->YER' => '400.000000000000', 'YER->SAR' => '0.002500000000'], $this->inForce());
        $this->assertNull(app(ExchangeRateService::class)->convert('100', 'SAR', 'USD'));
    }

    public function test_a_scheduled_rate_uses_the_latest_other_base(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));
        $this->base('SAR', '400')->assertCreated();
        $start = now()->addDay()->startOfSecond();
        $this->base('USD', '1600', ['valid_from' => $start->toIso8601String()])->assertCreated();
        $this->travel(2)->seconds();

        // SAR changes before the scheduled USD rate starts: the future USD↔SAR pair is rebuilt from the new SAR.
        $this->base('SAR', '320')->assertCreated();

        $this->travelTo($start->copy()->addMinute());
        $this->assertSame('5.000000000000', $this->inForce()['USD->SAR']);
    }

    public function test_validation_and_manual_entry_is_stopped(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));

        $this->postJson('/api/v1/admin/base-exchange-rates', ['currency' => 'USD'], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors(['yer_per_unit', 'source', 'expires_at'], 'errors');
        $this->base('YER', '1')->assertUnprocessable()->assertJsonValidationErrors(['currency'], 'errors');
        $this->base('USD', '-5')->assertUnprocessable()->assertJsonValidationErrors(['yer_per_unit'], 'errors');
        $this->base('USD', '1600', ['valid_from' => now()->subDay()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors(['valid_from'], 'errors');

        // D-163: no manual pair entry, no update, no delete.
        $this->postJson('/api/v1/admin/exchange-rates', ['from_currency' => 'YER', 'to_currency' => 'SAR'], self::ORIGIN)->assertStatus(405);
        $this->putJson('/api/v1/admin/exchange-rates/1', [], self::ORIGIN)->assertNotFound();
        $this->deleteJson('/api/v1/admin/exchange-rates/1', [], self::ORIGIN)->assertNotFound();
        $this->assertSame(0, DB::table('exchange_rates')->count());
    }

    public function test_old_manual_rates_stay_as_history_and_newer_computed_pairs_take_over(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));
        $old = app(ExchangeRateService::class)->record('YER', 'SAR', '0.0067', 'قديم', null, now()->addDays(30));
        $this->travel(2)->seconds();

        $this->base('SAR', '400')->assertCreated();

        $this->assertSame('0.002500000000', $this->inForce()['YER->SAR']);
        $this->assertSame('manual', ExchangeRate::query()->find($old->id)?->origin);
        $this->assertSame('0.006700000000', ExchangeRate::query()->find($old->id)?->rate); // never edited
        $this->getJson('/api/v1/admin/exchange-rates?from_currency=YER&to_currency=SAR', self::ORIGIN)
            ->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_other_roles_have_no_access(): void
    {
        $this->actingAsStaff($this->userWithRoles(['products_manager']));
        $this->getJson('/api/v1/admin/exchange-rates', self::ORIGIN)->assertForbidden();
        $this->getJson('/api/v1/admin/base-exchange-rates', self::ORIGIN)->assertForbidden();

        $this->bearer($this->userWithRoles(['reseller']))->postJson('/api/v1/admin/base-exchange-rates', [])->assertForbidden();
    }
}
