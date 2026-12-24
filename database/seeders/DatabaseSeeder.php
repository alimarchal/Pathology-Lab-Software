<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Production seeds the global permission list and, only if SEED_SUPERADMIN_* are set, the platform super admin; demo data is for local/testing. */
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);
        $this->call(SuperAdminSeeder::class);

        if (app()->environment(['local', 'testing'])) {
            $this->call(DemoSeeder::class);
            $this->call(DemoStaffSeeder::class);
            $this->call(AdminDemoSeeder::class);
            $this->call(AnalyzerProfileSeeder::class);
            $this->call(DemoActivitySeeder::class);

            if ($this->command !== null && env('SEED_SUPERADMIN_EMAIL', '') === '') {
                $this->command->newLine();
                $this->command->info('Demo logins (local/testing only):');
                $this->command->line('  Platform super admin  '.SuperAdminSeeder::DEMO_EMAIL.' / '.SuperAdminSeeder::DEMO_PASSWORD.'  (asked to change the password at first login)');
                $this->command->line('  Demo company owner    '.DemoSeeder::OWNER_EMAIL.' / '.DemoSeeder::OWNER_PASSWORD.'  (every other role: see README)');
            }
        }
    }
}
