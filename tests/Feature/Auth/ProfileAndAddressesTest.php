<?php

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\Hash;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Users\Models\Address;
use Modules\Users\Models\DeviceToken;

/** Profile, addresses (ownership / IDOR) and device tokens. */
class ProfileAndAddressesTest extends AuthTestCase
{
    private function addressPayload(array $overrides = []): array
    {
        return [
            'recipient_name' => 'Amal', 'phone' => '771234567',
            'delivery_zone_id' => DeliveryZone::factory()->create()->id,
            'address_line' => 'Hadda Street', ...$overrides,
        ];
    }

    public function test_profile_updates_only_allowed_fields(): void
    {
        $user = $this->customer();

        $this->bearer($user)->patchJson('/api/v1/me', [
            'name' => 'New Name', 'preferred_locale' => 'en', 'preferred_currency' => 'SAR',
            'phone' => '+967770000000', 'status' => 'suspended', 'roles' => ['system_admin'],
        ])->assertOk()->assertJsonPath('data.name', 'New Name')->assertJsonPath('data.preferred_currency', 'SAR');

        $user->refresh();
        $this->assertNotSame('+967770000000', $user->phone);
        $this->assertSame('active', $user->status->value);
        $this->assertFalse($user->roles()->where('code', 'system_admin')->exists());
    }

    public function test_unsupported_language_or_currency_is_rejected(): void
    {
        $this->bearer($this->customer())->patchJson('/api/v1/me', ['preferred_locale' => 'fr', 'preferred_currency' => 'EUR'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['preferred_locale', 'preferred_currency']]);
    }

    public function test_password_change_requires_the_current_password_and_signs_out_other_devices(): void
    {
        $user = $this->customer(['password' => Hash::make('old-pass-11')]);
        $user->createToken('other-device');
        $current = $user->createToken('this-device')->plainTextToken;

        $this->withToken($current)->postJson('/api/v1/me/password', ['current_password' => 'wrong', 'password' => 'new-pass-22'])
            ->assertStatus(422);
        $this->withToken($current)->postJson('/api/v1/me/password', ['current_password' => 'old-pass-11', 'password' => 'new-pass-22'])
            ->assertOk();

        $this->assertTrue(Hash::check('new-pass-22', $user->fresh()->password));
        $this->assertSame(['this-device'], $user->tokens()->pluck('name')->all());
    }

    public function test_first_address_becomes_default_and_default_moves(): void
    {
        $user = $this->customer();

        $first = $this->bearer($user)->postJson('/api/v1/me/addresses', $this->addressPayload())->assertCreated();
        $first->assertJsonPath('data.is_default', true)->assertJsonPath('data.phone', '+967771234567');

        $second = $this->bearer($user)->postJson('/api/v1/me/addresses', $this->addressPayload(['is_default' => true]))->assertCreated();

        $this->assertFalse(Address::query()->findOrFail($first->json('data.id'))->is_default);
        $this->assertTrue(Address::query()->findOrFail($second->json('data.id'))->is_default);
        $this->bearer($user)->getJson('/api/v1/me/addresses')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
    }

    public function test_another_users_address_is_not_found(): void
    {
        $owner = $this->customer();
        $address = Address::factory()->create(['user_id' => $owner->id]);
        $intruder = $this->customer();

        $this->bearer($intruder)->patchJson("/api/v1/me/addresses/{$address->id}", ['address_line' => 'Hacked'])
            ->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->bearer($intruder)->getJson('/api/v1/me/addresses')->assertOk()->assertJsonCount(0, 'data');
        $this->assertNotSame('Hacked', $address->fresh()->address_line);
    }

    public function test_deactivating_an_address_clears_its_default_flag(): void
    {
        $user = $this->customer();
        $id = $this->bearer($user)->postJson('/api/v1/me/addresses', $this->addressPayload())->json('data.id');

        $this->bearer($user)->patchJson("/api/v1/me/addresses/{$id}", ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.is_default', false);
        $this->bearer($user)->getJson('/api/v1/me/addresses')->assertJsonCount(0, 'data');
    }

    public function test_device_token_is_registered_and_moves_with_the_device(): void
    {
        $first = $this->customer();
        $second = $this->customer();

        $this->bearer($first)->postJson('/api/v1/me/device-tokens', ['token' => 'fcm-abc', 'platform' => 'android'])->assertCreated();
        $this->bearer($second)->postJson('/api/v1/me/device-tokens', ['token' => 'fcm-abc', 'platform' => 'android'])->assertOk();

        $this->assertSame($second->id, DeviceToken::query()->where('token', 'fcm-abc')->value('user_id'));

        $this->bearer($second)->deleteJson('/api/v1/me/device-tokens', ['token' => 'fcm-abc'])->assertOk();
        $this->assertDatabaseMissing('device_tokens', ['token' => 'fcm-abc']);
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    }
}
