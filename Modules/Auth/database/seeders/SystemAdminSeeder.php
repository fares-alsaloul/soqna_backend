<?php

namespace Modules\Auth\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\PermissionService;

/**
 * Development System Admin from .env (ADMIN_SEED_PHONE, ADMIN_SEED_PASSWORD). No password is stored in code.
 * Skipped when either value is empty, so production never gets a default admin by accident.
 */
class SystemAdminSeeder extends Seeder
{
    public function run(): void
    {
        $phone = (string) config('souqna.admin_seed.phone');
        $password = (string) config('souqna.admin_seed.password');

        if ($phone === '' || $password === '') {
            $this->command?->warn('SystemAdminSeeder skipped: set ADMIN_SEED_PHONE and ADMIN_SEED_PASSWORD in .env.');

            return;
        }

        $admin = User::query()->firstOrNew(['phone' => $phone]);
        $admin->forceFill([
            'name' => 'System Admin',
            'password' => $password,
            'phone_verified_at' => now(),
        ])->save();

        $role = Role::query()->where('code', 'system_admin')->firstOrFail();
        $admin->roles()->syncWithoutDetaching([$role->getKey()]);
        app(PermissionService::class)->flush();
    }
}
