<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Auth\Contracts\OtpSender;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\PermissionService;
use Tests\Support\FakeOtpSender;
use Tests\TestCase;

abstract class AuthTestCase extends TestCase
{
    use RefreshDatabase;

    protected FakeOtpSender $otp;

    protected function setUp(): void
    {
        parent::setUp();

        // Languages, currencies, roles, permissions, settings (rolled back after each test).
        $this->seed(DatabaseSeeder::class);
        Cache::flush();

        // Random codes by default; tests that need the fixed development code set it explicitly.
        config(['souqna.otp.fixed_code' => '']);

        $this->otp = new FakeOtpSender;
        $this->app->instance(OtpSender::class, $this->otp);
    }

    /** @param  list<string>  $roles */
    protected function userWithRoles(array $roles, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->roles()->attach(Role::query()->whereIn('code', $roles)->pluck('id'));
        app(PermissionService::class)->flush();

        return $user;
    }

    protected function customer(array $attributes = []): User
    {
        return $this->userWithRoles(['customer'], $attributes);
    }

    /** Signs a staff user in to the admin panel the way the SPA does (session guard). */
    protected function actingAsStaff(User $user): static
    {
        // Guards keep their resolved user between requests in one test; start clean.
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    protected function bearer(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }
}
