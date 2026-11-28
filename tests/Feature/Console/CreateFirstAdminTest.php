<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Modules\Audit\Models\AuditLog;
use Modules\Auth\Models\Role;
use Tests\Feature\Auth\AuthTestCase;

/** P27 task 12: the first production System Admin, created interactively with no password in .env or history. */
class CreateFirstAdminTest extends AuthTestCase
{
    private const PASSWORD = 'Strong-pass-2026';

    private function create(string $phone = '771234567', string $password = self::PASSWORD, ?string $again = null)
    {
        return $this->artisan('souqna:create-admin')
            ->expectsQuestion('Name', 'Owner')
            ->expectsQuestion('Mobile number (for example +9677XXXXXXXX)', $phone)
            ->expectsQuestion('Password (at least 10 characters, letters and numbers; not shown)', $password)
            ->expectsQuestion('Type the password again', $again ?? $password);
    }

    private function adminCount(): int
    {
        return Role::query()->where('code', 'system_admin')->firstOrFail()->users()->count();
    }

    public function test_it_creates_the_first_admin_who_can_sign_in_to_the_panel(): void
    {
        $this->assertSame(0, $this->adminCount());

        $this->create()->doesntExpectOutputToContain(self::PASSWORD)->assertExitCode(0);

        $admin = User::query()->where('phone', '+967771234567')->firstOrFail();
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->password));
        $this->assertNotNull($admin->phone_verified_at);
        $this->assertSame(1, $this->adminCount());

        $entry = AuditLog::query()->where('action', 'auth.first_admin_created')->firstOrFail();
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($entry->new_values));

        $this->withHeader('Origin', 'http://localhost:3000')->postJson('/api/v1/admin/auth/login', ['phone' => '+967771234567', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_it_refuses_when_a_system_admin_already_exists(): void
    {
        $this->userWithRoles(['system_admin']);

        $this->artisan('souqna:create-admin')
            ->expectsOutputToContain('A System Admin already exists')
            ->assertExitCode(1);
        $this->assertSame(1, $this->adminCount());
    }

    public function test_weak_or_mismatched_passwords_and_bad_numbers_create_nothing(): void
    {
        $this->create(password: 'short1')->assertExitCode(1);
        $this->create(password: 'onlyletterspassword')->assertExitCode(1);
        $this->create(again: 'Different-pass-2026')->assertExitCode(1);
        $this->create(phone: '12')->assertExitCode(1);

        $this->assertSame(0, $this->adminCount());
        $this->assertSame(0, AuditLog::query()->where('action', 'auth.first_admin_created')->count());
    }

    public function test_it_refuses_a_number_that_already_has_an_account(): void
    {
        $this->customer(['phone' => '+967771234567']);

        $this->create()->expectsOutputToContain('already has an account')->assertExitCode(1);
        $this->assertSame(0, $this->adminCount());
    }
}
