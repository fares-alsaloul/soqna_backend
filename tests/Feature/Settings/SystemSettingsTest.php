<?php

namespace Tests\Feature\Settings;

use Illuminate\Support\Facades\DB;
use Modules\Settings\Database\Seeders\StoreSettingSeeder;
use Modules\Settings\Services\SettingsRegistry;
use Tests\Feature\Auth\AuthTestCase;

/** P20 batch 1: settings, languages, currencies, app config and the audit log reader (D-155). */
class SystemSettingsTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private function admin(): static
    {
        return $this->actingAsStaff($this->userWithRoles(['system_admin']));
    }

    public function test_every_seeded_setting_has_a_definition(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(StoreSettingSeeder::SETTINGS), array_keys(SettingsRegistry::DEFINITIONS));
    }

    public function test_the_system_admin_reads_settings_and_policies_without_secrets(): void
    {
        $credentials = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($credentials, '{"private_key":"-----BEGIN PRIVATE KEY-----secret"}');
        config(['souqna.push.fcm_credentials_path' => $credentials, 'souqna.push.driver' => 'fcm']);

        $response = $this->admin()->getJson('/api/v1/admin/settings', self::ORIGIN)->assertOk()
            ->assertJsonPath('data.policies.taxes.enabled', false)
            ->assertJsonPath('data.policies.attribution.model', 'last_qualifying_click')
            ->assertJsonPath('data.policies.attribution.validity_days', 30)
            ->assertJsonPath('data.policies.payments.online_gateway', null)
            ->assertJsonPath('data.policies.push', ['driver' => 'fcm', 'configured' => true, 'decisions' => ['D-126']]);

        $settings = collect($response->json('data.settings'))->keyBy('key');
        $this->assertSame(30, $settings['referrals.validity_days']['value']);
        $this->assertTrue($settings['referrals.validity_days']['editable']);
        $this->assertFalse($settings['referrals.multi_reseller_policy']['editable']);
        $this->assertNotNull($settings['support.faq']['read_only_reason']);

        $body = $response->getContent();
        $this->assertStringNotContainsString($credentials, (string) $body);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $body);
        $this->assertStringNotContainsString((string) config('app.key'), (string) $body);
        foreach (['password', 'secret', 'token'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase('"'.$word.'"', (string) $body);
        }
    }

    public function test_updates_are_validated_per_key_atomic_and_audited(): void
    {
        $staff = $this->userWithRoles(['system_admin']);
        $this->actingAsStaff($staff);

        $this->patchJson('/api/v1/admin/settings', ['settings' => [
            'referrals.validity_days' => 45,
            'orders.cod_max_amount' => ['YER' => '500000', 'SAR' => '2000'],
            'app.maintenance' => ['enabled' => true, 'message' => ['ar' => 'صيانة قصيرة', 'en' => 'Short maintenance']],
            'payouts.four_eyes' => false, // unchanged: not reported
        ]], self::ORIGIN)->assertOk()->assertJsonPath('data.changed', ['referrals.validity_days', 'orders.cod_max_amount', 'app.maintenance']);
        $log = DB::table('audit_logs')->where('action', 'settings.updated')->where('actor_id', $staff->id)->first();
        $this->assertNotNull($log);
        $this->assertSame(30, json_decode($log->old_values, true)['referrals.validity_days']);
        $this->assertSame(45, json_decode($log->new_values, true)['referrals.validity_days']);

        // One bad key rejects the whole request.
        $this->patchJson('/api/v1/admin/settings', ['settings' => ['referrals.validity_days' => 60, 'reels.max_size_mb' => 0]], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('settings.reels.max_size_mb');
        $this->assertSame('45', (string) json_decode((string) DB::table('store_settings')->where('setting_key', 'referrals.validity_days')->value('value')));

        $this->patchJson('/api/v1/admin/settings', ['settings' => ['referrals.multi_reseller_policy' => 'split']], self::ORIGIN)->assertUnprocessable()
            ->assertJsonPath('errors', ['settings.referrals.multi_reseller_policy' => [__('settings.read_only', [], 'en')]]);
        $this->patchJson('/api/v1/admin/settings', ['settings' => ['support.whatsapp' => '+967771234567']], self::ORIGIN)->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['settings' => ['nope.key' => 1]], self::ORIGIN)->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['settings' => ['orders.cod_max_amount' => ['EUR' => '10']]], self::ORIGIN)->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['settings' => ['app.min_version_android' => 'v1']], self::ORIGIN)->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['settings' => ['app.min_version_android' => '1.2.0', 'files.private_retention_days' => null]], self::ORIGIN)->assertOk();
        $this->patchJson('/api/v1/admin/settings', ['settings' => []], self::ORIGIN)->assertUnprocessable();
    }

    public function test_only_settings_manage_reads_or_changes_settings(): void
    {
        foreach (['store_admin', 'finance_staff', 'customer_service', 'warehouse_staff'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->getJson('/api/v1/admin/settings', self::ORIGIN)->assertForbidden();
            $this->patchJson('/api/v1/admin/settings', ['settings' => ['referrals.validity_days' => 10]], self::ORIGIN)->assertForbidden();
            $this->patchJson('/api/v1/admin/currencies/SAR', ['is_active' => false], self::ORIGIN)->assertForbidden();
            $this->getJson('/api/v1/admin/audit-logs', self::ORIGIN)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer())->getJson('/api/v1/admin/settings')->assertForbidden();
    }

    public function test_languages_currencies_and_app_config(): void
    {
        $this->getJson('/api/v1/app-config', ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.min_version', ['android' => null, 'ios' => null])
            ->assertJsonPath('data.maintenance', ['enabled' => false, 'message' => null])
            ->assertJsonPath('data.default_currency', 'YER')->assertJsonCount(3, 'data.currencies')
            ->assertJsonPath('data.default_language', 'ar');

        $this->admin();
        $this->patchJson('/api/v1/admin/languages/ar', ['is_active' => false], self::ORIGIN)->assertStatus(409);
        $this->patchJson('/api/v1/admin/currencies/YER', ['is_active' => false], self::ORIGIN)->assertStatus(409);
        $this->patchJson('/api/v1/admin/languages/xx', ['is_active' => false], self::ORIGIN)->assertNotFound();
        $this->patchJson('/api/v1/admin/languages/en', ['is_active' => false], self::ORIGIN)->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson('/api/v1/admin/currencies/sar', ['is_active' => false], self::ORIGIN)->assertOk()->assertJsonPath('data', [
            'code' => 'SAR', 'name' => 'ريال سعودي', 'symbol' => 'ر.س', 'decimal_places' => 2, 'is_active' => false,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.currency_updated']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.language_updated']);
        $this->getJson('/api/v1/admin/currencies', self::ORIGIN)->assertOk()->assertJsonCount(3, 'data');
        $this->patchJson('/api/v1/admin/settings', ['settings' => [
            'app.min_version_ios' => '1.4.0',
            'app.maintenance' => ['enabled' => true, 'message' => ['ar' => 'نعود قريباً']],
        ]], self::ORIGIN)->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/app-config', ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('data.min_version.ios', '1.4.0')
            ->assertJsonPath('data.maintenance', ['enabled' => true, 'message' => 'نعود قريباً']) // Arabic fallback
            ->assertJsonCount(1, 'data.languages')->assertJsonPath('data.languages.0.code', 'ar')
            ->assertJsonCount(2, 'data.currencies');

        // A customer who preferred SAR now sees YER; asking for SAR explicitly is refused.
        $sar = $this->customer(['preferred_currency' => 'SAR']);
        $this->bearer($sar)->getJson('/api/v1/products')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/products?currency=SAR')->assertUnprocessable()->assertJsonValidationErrors('currency');
    }

    public function test_the_audit_log_reader_filters_and_hides_the_ip(): void
    {
        $staff = $this->userWithRoles(['system_admin']);
        $this->actingAsStaff($staff);
        $this->patchJson('/api/v1/admin/settings', ['settings' => ['referrals.validity_days' => 20]], self::ORIGIN)->assertOk();
        $this->patchJson('/api/v1/admin/currencies/USD', ['is_active' => false], self::ORIGIN)->assertOk();

        $this->getJson('/api/v1/admin/audit-logs?action=settings.', self::ORIGIN)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.action', 'settings.currency_updated')->assertJsonPath('data.0.actor', ['id' => $staff->id, 'name' => $staff->name])
            ->assertJsonPath('data.1.new_values', ['referrals.validity_days' => 20])
            ->assertJsonMissingPath('data.0.ip_hash');
        $this->getJson('/api/v1/admin/audit-logs?action=settings.updated', self::ORIGIN)->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/audit-logs?actor_id={$staff->id}&from=".now()->subDay()->toDateString(), self::ORIGIN)->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/audit-logs?to='.now()->subDays(2)->toDateString().'&from='.now()->subDays(3)->toDateString(), self::ORIGIN)->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/audit-logs?action=DROP%20TABLE', self::ORIGIN)->assertUnprocessable();
        $this->assertNotNull($this->getJson('/api/v1/admin/audit-logs', self::ORIGIN)->json('meta.total'));
    }
}
