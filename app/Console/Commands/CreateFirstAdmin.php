<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\PermissionService;

/**
 * P27 task 12: creates the first System Admin on a new server, without putting a password in .env, in the shell
 * history or in the repository. Run it once, on the server, in an interactive terminal:
 *
 *     php artisan souqna:create-admin
 *
 * The password is typed twice and never shown. The command refuses when a System Admin already exists; every
 * further staff account is created from the admin panel, where it is audited and permission-checked.
 */
class CreateFirstAdmin extends Command
{
    protected $signature = 'souqna:create-admin';

    protected $description = 'Create the first System Admin interactively (refuses when one already exists)';

    public function handle(AuditLogger $audit, PermissionService $permissions): int
    {
        $role = Role::query()->where('code', 'system_admin')->first();
        if ($role === null) {
            $this->components->error('The system_admin role is missing: run "php artisan db:seed --force" first.');

            return self::FAILURE;
        }

        if ($role->users()->exists()) {
            $this->components->error('A System Admin already exists. Create other staff accounts from the admin panel.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Name'));
        $phone = PhoneNumber::normalize((string) $this->ask('Mobile number (for example +9677XXXXXXXX)'));
        $password = (string) $this->secret('Password (at least 10 characters, letters and numbers; not shown)');
        $confirmation = (string) $this->secret('Type the password again');

        $validator = Validator::make(
            ['name' => $name, 'phone' => $phone, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'name' => ['required', 'string', 'max:120'],
                'phone' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'],
                'password' => ['required', 'string', 'confirmed', Password::min(10)->letters()->numbers(), 'max:72'],
            ],
            ['phone.required' => 'The mobile number is not valid.', 'phone.regex' => 'The mobile number is not valid.'],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        if (User::query()->where('phone', $phone)->exists()) {
            $this->components->error('This mobile number already has an account.');

            return self::FAILURE;
        }

        $admin = DB::transaction(function () use ($name, $phone, $password, $role, $audit): User {
            $admin = new User;
            $admin->forceFill([
                'name' => $name,
                'phone' => $phone,
                'password' => $password,
                'phone_verified_at' => now(),
            ])->save();
            $admin->roles()->attach($role->getKey());

            $audit->record('auth.first_admin_created', $admin, after: ['phone' => PhoneNumber::mask($phone)], actor: $admin, meta: ['via' => 'console']);

            return $admin;
        });
        $permissions->flush();

        $this->components->info('System Admin created for '.PhoneNumber::mask((string) $admin->phone).'. Sign in to the admin panel.');

        return self::SUCCESS;
    }
}
