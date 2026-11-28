<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Audit\Models\AuditLog;
use Modules\Auth\Enums\OtpCodePurpose;
use Modules\Auth\Models\OtpCode;
use Modules\Auth\Services\OtpService;

/** P08 acceptance 1 (registration) and the OTP rules (expiry, single use, attempts, limits). */
class RegistrationAndOtpTest extends AuthTestCase
{
    private const PHONE = '+967771234567';

    private function requestOtp(string $phone = '771234567'): void
    {
        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => $phone])->assertOk();
    }

    private function register(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/register', [
            'name' => 'Amal',
            'phone' => self::PHONE,
            'password' => 'secret-pass-1',
            'otp' => $this->otp->lastCodeFor(self::PHONE),
            ...$overrides,
        ]);
    }

    public function test_customer_registers_with_otp_and_gets_a_token(): void
    {
        $this->requestOtp('0771234567');

        $response = $this->register(['device_name' => 'Pixel 8']);

        $response->assertOk()
            ->assertJsonPath('data.user.phone', self::PHONE)
            ->assertJsonPath('data.user.is_reseller', false)
            ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'phone', 'preferred_locale', 'preferred_currency']]]);

        $user = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertSame(['customer'], $user->roles()->pluck('code')->all());
        $this->assertNotNull($user->phone_verified_at);
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $response->json('data.user.id'));
        $this->assertSame('Pixel 8', $user->tokens()->firstOrFail()->name);
        $this->assertTrue(AuditLog::query()->where('action', 'auth.registered')->where('subject_id', $user->id)->exists());
    }

    public function test_role_and_status_in_the_request_are_ignored(): void
    {
        $this->requestOtp();

        $this->register(['role' => 'system_admin', 'roles' => ['system_admin'], 'status' => 'suspended', 'is_admin' => true])->assertOk();

        $user = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertSame(['customer'], $user->roles()->pluck('code')->all());
        $this->assertSame('active', $user->status->value);
    }

    public function test_registered_phone_is_rejected(): void
    {
        $this->customer(['phone' => self::PHONE]);

        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => self::PHONE])
            ->assertStatus(409)->assertJsonPath('code', 'PHONE_ALREADY_REGISTERED');
        $this->register(['otp' => '123456'])->assertStatus(409)->assertJsonPath('code', 'PHONE_ALREADY_REGISTERED');
    }

    public function test_duplicate_email_is_not_possible_because_registration_has_no_email(): void
    {
        // Registration is by phone only (D-36); email is optional and set from the profile, where it is unique.
        $this->requestOtp();
        $this->register(['email' => 'taken@example.com'])->assertOk();
        $this->assertNull(User::query()->where('phone', self::PHONE)->value('email'));
    }

    public function test_wrong_code_is_rejected(): void
    {
        $this->requestOtp();

        $this->register(['otp' => $this->wrongCode()])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');
        $this->assertDatabaseMissing('users', ['phone' => self::PHONE]);
    }

    public function test_expired_code_is_rejected(): void
    {
        $this->requestOtp();
        $this->travel(6)->minutes();

        $this->register()->assertStatus(422)->assertJsonPath('code', 'OTP_EXPIRED');
    }

    public function test_used_code_is_rejected(): void
    {
        $service = app(OtpService::class);
        $service->issue(self::PHONE, OtpCodePurpose::PasswordReset, 'ar');
        $code = (string) $this->otp->lastCodeFor(self::PHONE);

        $service->verify(self::PHONE, OtpCodePurpose::PasswordReset, $code);

        $this->expectExceptionMessage('OTP_EXPIRED');
        $service->verify(self::PHONE, OtpCodePurpose::PasswordReset, $code);
    }

    public function test_too_many_wrong_codes_lock_the_code(): void
    {
        $this->requestOtp();
        $right = $this->otp->lastCodeFor(self::PHONE);

        for ($i = 1; $i < 5; $i++) {
            $this->register(['otp' => $this->wrongCode()])->assertStatus(422);
        }
        $this->register(['otp' => $this->wrongCode()])->assertStatus(429)->assertJsonPath('code', 'OTP_ATTEMPTS_EXCEEDED');

        // Even the right code no longer works.
        $this->register(['otp' => $right])->assertStatus(429)->assertJsonPath('code', 'OTP_ATTEMPTS_EXCEEDED');
    }

    public function test_code_is_stored_only_as_a_hash(): void
    {
        $this->requestOtp();
        $code = (string) $this->otp->lastCodeFor(self::PHONE);

        $stored = OtpCode::query()->latest('id')->firstOrFail();
        $this->assertNotSame($code, $stored->code_hash);
        $this->assertStringNotContainsString($code, $stored->code_hash);
        $this->assertSame(64, strlen($stored->code_hash));
    }

    public function test_new_request_replaces_the_previous_code(): void
    {
        $this->requestOtp();
        $first = $this->otp->lastCodeFor(self::PHONE);
        $this->travel(61)->seconds();
        $this->requestOtp();

        if ($first !== $this->otp->lastCodeFor(self::PHONE)) {
            $this->register(['otp' => $first])->assertStatus(422);
        }
        $this->register()->assertOk();
    }

    public function test_resend_waits_for_the_cooldown(): void
    {
        $this->requestOtp();

        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => self::PHONE])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');

        $this->travel(61)->seconds();
        $this->requestOtp();
    }

    public function test_hourly_send_limit(): void
    {
        config(['souqna.otp.resend_cooldowns' => [0], 'souqna.otp.max_per_hour' => 3]);

        $this->requestOtp();
        $this->requestOtp();
        $this->requestOtp();
        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => self::PHONE])->assertStatus(429);
    }

    public function test_sending_is_blocked_after_too_many_wrong_codes(): void
    {
        config(['souqna.otp.resend_cooldowns' => [0], 'souqna.otp.failed_limit' => 3]);

        $this->requestOtp();
        foreach (range(1, 3) as $i) {
            $this->register(['otp' => $this->wrongCode()]);
        }

        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => self::PHONE])->assertStatus(429);
    }

    public function test_only_yemeni_numbers_are_accepted_at_launch(): void
    {
        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => '+966501234567'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['phone']]);
        $this->assertSame([], $this->otp->sent);
    }

    public function test_fixed_development_code_is_used_when_configured(): void
    {
        config(['souqna.otp.fixed_code' => '123456']);

        $this->requestOtp();

        $this->assertSame('123456', $this->otp->lastCodeFor(self::PHONE));
        $this->register(['otp' => '123456'])->assertOk();
    }

    public function test_fixed_code_is_ignored_in_production(): void
    {
        config(['souqna.otp.fixed_code' => '123456']);
        $this->app['env'] = 'production';

        $codes = collect(range(1, 5))->map(fn () => app(OtpService::class)->newCode());

        $this->app['env'] = 'testing';
        $this->assertFalse($codes->every(fn (string $code) => $code === '123456'));
        $codes->each(fn (string $code) => $this->assertMatchesRegularExpression('/^\d{6}$/', $code));
    }

    private function wrongCode(): string
    {
        $right = (string) $this->otp->lastCodeFor(self::PHONE);

        return $right === '000000' ? '111111' : '000000';
    }
}
