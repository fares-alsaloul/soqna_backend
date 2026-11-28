<?php

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/** P27 security fixes: idle expiry of app tokens (S-03) and the admin panel's own rate limit (S-07). */
class TokenExpiryAndAdminLimitTest extends AuthTestCase
{
    private function tokenFor(\App\Models\User $user): array
    {
        $new = $user->createToken('phone');

        return [$new->plainTextToken, $new->accessToken];
    }

    private function me(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/v1/me/addresses');
    }

    public function test_an_app_token_unused_for_the_idle_period_stops_working(): void
    {
        config(['souqna.auth.token_idle_days' => 60]);
        [$plain, $token] = $this->tokenFor($this->customer());

        $this->me($plain)->assertOk();

        $this->travel(61)->days();
        $this->me($plain)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_using_the_token_restarts_the_idle_period(): void
    {
        config(['souqna.auth.token_idle_days' => 60]);
        [$plain] = $this->tokenFor($this->customer());

        // Used every 50 days: never 60 days idle, so it keeps working well past 60 days from creation.
        foreach (range(1, 3) as $_) {
            $this->travel(50)->days();
            $this->me($plain)->assertOk();
        }
    }

    public function test_a_fresh_token_never_used_expires_from_its_creation(): void
    {
        config(['souqna.auth.token_idle_days' => 60]);
        [$plain, $token] = $this->tokenFor($this->customer());
        $this->assertNull(PersonalAccessToken::find($token->id)->last_used_at);

        $this->travel(59)->days();
        $this->me($plain)->assertOk();
    }

    public function test_zero_turns_the_expiry_off(): void
    {
        config(['souqna.auth.token_idle_days' => 0]);
        [$plain] = $this->tokenFor($this->customer());

        $this->travel(400)->days();
        $this->me($plain)->assertOk();
    }

    public function test_a_revoked_token_stays_rejected(): void
    {
        [$plain, $token] = $this->tokenFor($this->customer());
        $token->delete();

        $this->me($plain)->assertStatus(401);
    }

    public function test_admin_routes_have_their_own_higher_limit(): void
    {
        config(['souqna.rate_limits.api_per_minute' => 3, 'souqna.rate_limits.admin_per_minute' => 6]);
        Cache::flush();
        $admin = $this->userWithRoles(['system_admin']);

        // More than the app limit (3), within the admin limit (6).
        foreach (range(1, 6) as $_) {
            $this->actingAsStaff($admin)->getJson('/api/v1/admin/me')->assertOk();
        }
        $this->actingAsStaff($admin)->getJson('/api/v1/admin/me')->assertStatus(429);
    }

    public function test_admin_use_does_not_spend_the_app_budget(): void
    {
        config(['souqna.rate_limits.api_per_minute' => 3, 'souqna.rate_limits.admin_per_minute' => 6]);
        Cache::flush();
        $user = $this->userWithRoles(['system_admin', 'customer']);

        foreach (range(1, 5) as $_) {
            $this->actingAsStaff($user)->getJson('/api/v1/admin/me')->assertOk();
        }

        // The app routes still have their full budget of 3, then refuse the 4th.
        foreach (range(1, 3) as $_) {
            $this->actingAsStaff($user)->getJson('/api/v1/me/addresses')->assertOk();
        }
        $this->actingAsStaff($user)->getJson('/api/v1/me/addresses')->assertStatus(429);
    }
}
