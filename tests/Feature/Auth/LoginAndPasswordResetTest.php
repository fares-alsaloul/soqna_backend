<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Modules\Audit\Models\AuditLog;

/** P08 acceptance 2 (sign-in, lockout, sign-out) and password reset. */
class LoginAndPasswordResetTest extends AuthTestCase
{
    private const PHONE = '+967771234567';

    private function login(string $password = 'secret-pass-1', array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['phone' => self::PHONE, 'password' => $password, ...$extra]);
    }

    private function makeCustomer(array $attributes = []): User
    {
        return $this->customer(['phone' => self::PHONE, 'password' => Hash::make('secret-pass-1'), ...$attributes]);
    }

    public function test_login_returns_a_token(): void
    {
        $user = $this->makeCustomer();

        $response = $this->login(extra: ['device_name' => 'iPhone']);

        $response->assertOk()->assertJsonPath('data.user.id', $user->public_id)->assertJsonStructure(['data' => ['token']]);
        $this->withToken($response->json('data.token'))->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.phone', self::PHONE);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertTrue(AuditLog::query()->where('action', 'auth.login.succeeded')->where('subject_id', $user->id)->exists());
    }

    public function test_local_phone_format_is_accepted(): void
    {
        $this->makeCustomer();

        $this->postJson('/api/v1/auth/login', ['phone' => '٠٧٧١٢٣٤٥٦٧', 'password' => 'secret-pass-1'])->assertOk();
    }

    public function test_wrong_password_or_unknown_phone_give_the_same_error(): void
    {
        $this->makeCustomer();

        $this->login('wrong-password')->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->postJson('/api/v1/auth/login', ['phone' => '+967779999999', 'password' => 'whatever-1'])
            ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->assertTrue(AuditLog::query()->where('action', 'auth.login.failed')->exists());
    }

    public function test_account_is_locked_after_repeated_failures(): void
    {
        $this->makeCustomer();

        foreach (range(1, 5) as $i) {
            $this->login('wrong-password')->assertStatus(401);
        }

        // Locked: even the right password is refused until the lockout ends.
        $this->login()->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS')->assertHeader('Retry-After');

        $this->travel(16)->minutes();
        $this->login()->assertOk();
    }

    public function test_suspended_account_cannot_sign_in(): void
    {
        $this->makeCustomer(['status' => 'suspended']);

        $this->login()->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_SUSPENDED');
    }

    public function test_logout_revokes_the_current_token_only(): void
    {
        $user = $this->makeCustomer();
        $current = $user->createToken('phone')->plainTextToken;
        $other = $user->createToken('tablet')->plainTextToken;

        $this->withToken($current)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($current)->getJson('/api/v1/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/me')->assertOk();
    }

    public function test_logout_from_all_devices(): void
    {
        $user = $this->makeCustomer();
        $current = $user->createToken('phone')->plainTextToken;
        $user->createToken('tablet');

        $this->withToken($current)->postJson('/api/v1/auth/logout', ['all_devices' => true])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_password_reset_with_otp_signs_out_everywhere(): void
    {
        $user = $this->makeCustomer();
        $user->createToken('old-device');

        $this->postJson('/api/v1/auth/password/request-otp', ['phone' => self::PHONE])->assertOk();
        $code = $this->otp->lastCodeFor(self::PHONE);

        $this->postJson('/api/v1/auth/password/reset', ['phone' => self::PHONE, 'otp' => $code, 'password' => 'new-secret-22'])
            ->assertOk();

        $this->assertTrue(Hash::check('new-secret-22', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->login('new-secret-22')->assertOk();

        // The code cannot be used twice.
        $this->postJson('/api/v1/auth/password/reset', ['phone' => self::PHONE, 'otp' => $code, 'password' => 'another-33'])
            ->assertStatus(422)->assertJsonPath('code', 'OTP_EXPIRED');
    }

    public function test_reset_request_does_not_reveal_unknown_numbers(): void
    {
        $known = $this->postJson('/api/v1/auth/password/request-otp', ['phone' => '+967779999999']);

        $known->assertOk()->assertJsonPath('success', true);
        $this->assertSame([], $this->otp->sent);
    }

    public function test_password_rules_are_enforced(): void
    {
        $this->postJson('/api/v1/auth/password/reset', ['phone' => self::PHONE, 'otp' => '123456', 'password' => 'short'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
    }
}
