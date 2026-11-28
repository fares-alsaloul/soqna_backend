<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Auth\Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Auth\Database\Seeders\SystemAdminSeeder;
use Modules\Settings\Database\Seeders\StoreSettingSeeder;

/**
 * Seeds every environment, in dependency order. Module seeders live in their modules (02-backend.md §2.5).
 * Development sample data runs only in the local environment.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ReferenceDataSeeder::class,
            RolesAndPermissionsSeeder::class,
            StoreSettingSeeder::class,
            SystemAdminSeeder::class,
        ]);

        if (app()->environment('local')) {
            $this->call(DevelopmentSeeder::class);
        }
    }
}
