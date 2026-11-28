<?php

namespace Tests\Feature\Database;

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Currency\Models\Currency;
use Modules\Settings\Database\Seeders\StoreSettingSeeder;
use Modules\Settings\Models\Language;
use Modules\Settings\Models\StoreSetting;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase seeds only on the first migration of a test run, so seed the full set here (rolled back after each test).
        $this->seed(DatabaseSeeder::class);
    }

    public function test_languages_are_arabic_and_english_with_arabic_rtl(): void
    {
        $this->assertSame(['ar', 'en'], Language::query()->orderBy('sort_order')->pluck('code')->all());
        $this->assertSame('rtl', Language::query()->find('ar')->direction->value);
        $this->assertSame('ltr', Language::query()->find('en')->direction->value);
    }

    public function test_currencies_have_the_approved_decimal_places(): void
    {
        $this->assertSame(
            ['SAR' => 2, 'USD' => 2, 'YER' => 0],
            Currency::query()->orderBy('code')->pluck('decimal_places', 'code')->all(),
        );
    }

    public function test_roles_and_permissions_match_the_matrix(): void
    {
        $this->assertSame(count(RolesAndPermissionsSeeder::ROLES), Role::query()->count());
        $this->assertSame(count(RolesAndPermissionsSeeder::GRANTS), Permission::query()->count());

        $systemAdmin = Role::query()->where('code', 'system_admin')->firstOrFail();
        $this->assertSame(Permission::query()->count(), $systemAdmin->permissions()->count());

        foreach (RolesAndPermissionsSeeder::GRANTS as $permission => $holders) {
            $actual = Permission::query()->where('code', $permission)->firstOrFail()
                ->roles()->pluck('code')->sort()->values()->all();
            $expected = collect(['system_admin', ...$holders])->sort()->values()->all();
            $this->assertSame($expected, $actual, "Grants for {$permission}");
        }

        // D-104 (resolves P-7): finance staff verify wallet transfers; the orders officer may only view them.
        $this->assertSame(['finance_staff', 'system_admin'], Permission::query()->where('code', 'payment_transfers.verify')->firstOrFail()->roles()->pluck('code')->sort()->values()->all());
        $this->assertSame(['finance_staff', 'orders_officer', 'system_admin'], Permission::query()->where('code', 'payment_transfers.view')->firstOrFail()->roles()->pluck('code')->sort()->values()->all());

        foreach (['customer', 'reseller'] as $code) {
            $this->assertSame(0, Role::query()->where('code', $code)->firstOrFail()->permissions()->count());
        }
    }

    public function test_open_question_settings_exist_without_values(): void
    {
        foreach (StoreSettingSeeder::SETTINGS as $key => $setting) {
            $this->assertSame($setting['value'], StoreSetting::query()->findOrFail($key)->value, $key);
        }

        // U-01 and U-03 were decided on 2026-11-22 (D-93, D-95); still-open settings stay unset.
        $this->assertSame(30, StoreSetting::query()->findOrFail('referrals.validity_days')->value);
        $this->assertSame(7, StoreSetting::query()->findOrFail('commissions.return_period_days')->value);
        $this->assertNull(StoreSetting::query()->findOrFail('payouts.rules')->value, 'Payout minimums and fees are still open.');
    }

    public function test_a_decided_value_fills_a_setting_left_empty_but_never_overwrites(): void
    {
        StoreSetting::query()->whereKey('referrals.validity_days')->update(['value' => null]);
        StoreSetting::query()->whereKey('commissions.return_period_days')->update(['value' => json_encode(14)]);

        $this->seed(StoreSettingSeeder::class);

        $this->assertSame(30, StoreSetting::query()->findOrFail('referrals.validity_days')->value);
        $this->assertSame(14, StoreSetting::query()->findOrFail('commissions.return_period_days')->value, 'An admin value is kept.');
    }

    public function test_seeders_can_run_twice_without_duplicates(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(count(RolesAndPermissionsSeeder::ROLES), Role::query()->count());
        $this->assertSame(count(StoreSettingSeeder::SETTINGS), StoreSetting::query()->count());
    }

    /** P26: the development sample data reconciles, stock and wallets alike (opening stock is a stock_in movement). */
    public function test_development_data_reconciles(): void
    {
        $this->app['env'] = 'local';
        $this->seed(DevelopmentSeeder::class);
        $this->app['env'] = 'testing';

        $this->assertGreaterThan(0, DB::table('stock_movements')->where('movement_type', 'stock_in')->count());
        $this->artisan('inventory:reconcile')->assertSuccessful();
        $this->artisan('wallets:reconcile')->assertSuccessful();
    }
}
