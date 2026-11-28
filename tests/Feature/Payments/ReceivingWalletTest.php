<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Models\PaymentTransferAttempt;
use Tests\Feature\Auth\AuthTestCase;

/** P14 batch 2: the store's receiving wallets (D-92), per currency (D-102), and what the customer sees (D-87). */
class ReceivingWalletTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->customer(['preferred_currency' => 'YER']);
    }

    /** @param  array<string, mixed>  $overrides */
    private function create(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/v1/admin/payment-receiving-wallets', array_merge([
            'wallet_type' => 'محفظة أ', 'wallet_number' => '777123456', 'holder_name' => 'متجر سوقنا', 'currencies' => ['yer'],
        ], $overrides), self::ORIGIN);
    }

    public function test_finance_staff_manage_wallets_and_changes_are_audited(): void
    {
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));

        $id = $this->create()->assertCreated()
            ->assertJsonPath('data.currencies', ['YER'])
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.receiving_wallet_created']);

        $this->patchJson("/api/v1/admin/payment-receiving-wallets/{$id}", ['currencies' => ['YER', 'SAR'], 'holder_name' => 'سوقنا'], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.currencies', ['SAR', 'YER'])
            ->assertJsonPath('data.holder_name', 'سوقنا');
        $this->patchJson("/api/v1/admin/payment-receiving-wallets/{$id}", ['is_active' => false], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.is_active', false)->assertJsonPath('data.currencies', ['SAR', 'YER']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.receiving_wallet_updated']);

        $this->getJson('/api/v1/admin/payment-receiving-wallets', self::ORIGIN)->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson('/api/v1/admin/payment-receiving-wallets/999999', ['is_active' => true], self::ORIGIN)->assertNotFound();
    }

    public function test_wallet_input_is_validated(): void
    {
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));

        $this->create(['currencies' => []])->assertUnprocessable()->assertJsonValidationErrors('currencies');
        $this->create(['currencies' => ['XXX']])->assertUnprocessable()->assertJsonValidationErrors('currencies.0');
        $this->create(['wallet_number' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('wallet_number');
        $this->create(['holder_name' => ''])->assertUnprocessable()->assertJsonValidationErrors('holder_name');
        $this->create()->assertCreated();
        $this->create()->assertUnprocessable()->assertJsonValidationErrors('wallet_number'); // same type and number
        $this->create(['wallet_type' => 'محفظة ب'])->assertCreated();
    }

    public function test_only_payment_wallets_manage(): void
    {
        foreach (['orders_officer', 'customer_service', 'products_manager'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->getJson('/api/v1/admin/payment-receiving-wallets', self::ORIGIN)->assertForbidden();
            $this->create()->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->getJson('/api/v1/admin/payment-receiving-wallets')->assertForbidden();
        $this->assertSame(0, PaymentReceivingWallet::query()->count());
    }

    public function test_customer_sees_only_active_wallets_for_the_currency(): void
    {
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $yer = $this->create()->json('data.id');
        $this->create(['wallet_type' => 'محفظة ب', 'currencies' => ['SAR']]);
        $off = $this->create(['wallet_type' => 'محفظة ج', 'is_active' => false])->json('data.id');
        $this->app['auth']->forgetGuards();

        $this->bearer($this->customer)->getJson('/api/v1/payment-receiving-wallets')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', ['id' => $yer, 'wallet_type' => 'محفظة أ', 'wallet_number' => '777123456', 'holder_name' => 'متجر سوقنا', 'logo_url' => null, 'android_package' => null, 'ios_url' => null]);
        $this->bearer($this->customer)->getJson('/api/v1/payment-receiving-wallets?currency=SAR')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.wallet_type', 'محفظة ب');
        $this->bearer($this->customer)->getJson('/api/v1/payment-receiving-wallets?currency=USD')->assertJsonCount(0, 'data');
        $this->assertNotContains($off, array_column($this->bearer($this->customer)->getJson('/api/v1/payment-receiving-wallets')->json('data'), 'id'));

        // D-87: wallet transfer is offered per currency.
        $this->bearer($this->customer)->getJson('/api/v1/payment-methods?currency=USD')->assertJsonCount(1, 'data');
        $this->bearer($this->customer)->getJson('/api/v1/payment-methods?currency=SAR')->assertJsonCount(2, 'data');
    }

    /** D-170: a logo kept whole and shrunk to 256 px, and the app to open, shown to customers. */
    public function test_wallet_logo_and_app_link(): void
    {
        Storage::fake((string) config('souqna.catalog.images.disk'));
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $id = $this->create(['android_package' => 'com.example.wallet', 'ios_url' => 'https://apps.apple.com/app/id123'])->assertCreated()
            ->assertJsonPath('data.android_package', 'com.example.wallet')->json('data.id');

        $this->create(['wallet_type' => 'ب', 'android_package' => 'not a package'])->assertUnprocessable()->assertJsonValidationErrors('android_package');
        $this->create(['wallet_type' => 'ب', 'ios_url' => 'http://x.test'])->assertUnprocessable()->assertJsonValidationErrors('ios_url');

        $url = "/api/v1/admin/payment-receiving-wallets/{$id}/logo";
        $first = $this->post($url, ['logo' => UploadedFile::fake()->image('a.png', 600, 300)], self::ORIGIN)->assertOk()->json('data.logo_url');
        $this->assertNotNull($first);
        $path = (string) PaymentReceivingWallet::query()->findOrFail($id)->logo_path;
        $disk = Storage::disk((string) config('souqna.catalog.images.disk'));
        [$w, $h] = getimagesizefromstring((string) $disk->get($path)) ?: [0, 0];
        $this->assertSame([256, 128], [$w, $h]);

        $this->post($url, ['logo' => UploadedFile::fake()->image('b.png', 20, 20)], self::ORIGIN + ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('logo');
        $this->post($url, ['logo' => UploadedFile::fake()->image('c.webp', 300, 300)], self::ORIGIN)->assertOk();
        $disk->assertMissing($path);

        $this->patchJson("/api/v1/admin/payment-receiving-wallets/{$id}", ['android_package' => null], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.android_package', null);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/payment-receiving-wallets')->assertOk()
            ->assertJsonPath('data.0.ios_url', 'https://apps.apple.com/app/id123')
            ->assertJsonPath('data.0.android_package', null);
        $this->assertNotNull($this->getJson('/api/v1/payment-receiving-wallets')->json('data.0.logo_url'));

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->deleteJson($url, [], self::ORIGIN)->assertOk()->assertJsonPath('data.logo_url', null);
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->post($url, ['logo' => UploadedFile::fake()->image('a.png', 300, 300)], self::ORIGIN)->assertForbidden();
    }

    /** D-170: delete only a wallet no transfer was sent to; its logo goes too. */
    public function test_delete_wallet_without_transfers(): void
    {
        Storage::fake((string) config('souqna.catalog.images.disk'));
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $id = $this->create()->json('data.id');
        $this->post("/api/v1/admin/payment-receiving-wallets/{$id}/logo", ['logo' => UploadedFile::fake()->image('a.png', 300, 300)], self::ORIGIN)->assertOk();
        $logo = (string) PaymentReceivingWallet::query()->findOrFail($id)->logo_path;

        $this->deleteJson("/api/v1/admin/payment-receiving-wallets/{$id}", [], self::ORIGIN)->assertOk();
        $this->assertDatabaseMissing('payment_receiving_wallets', ['id' => $id]);
        $this->assertDatabaseMissing('payment_receiving_wallet_currencies', ['wallet_id' => $id]);
        Storage::disk((string) config('souqna.catalog.images.disk'))->assertMissing($logo);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.receiving_wallet_deleted']);
        $this->deleteJson("/api/v1/admin/payment-receiving-wallets/{$id}", [], self::ORIGIN)->assertNotFound();

        $used = $this->create(['wallet_type' => 'مستخدمة'])->json('data.id');
        PaymentTransferAttempt::factory()->create(['wallet_id' => $used]);
        $this->deleteJson("/api/v1/admin/payment-receiving-wallets/{$used}", [], self::ORIGIN)
            ->assertStatus(409)->assertJsonPath('code', 'CONFLICT_STATE');
        $this->assertDatabaseHas('payment_receiving_wallets', ['id' => $used]);

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->deleteJson("/api/v1/admin/payment-receiving-wallets/{$used}", [], self::ORIGIN)->assertForbidden();
    }
}
