<?php

namespace Database\Seeders;

use App\Support\Platform\SuperAdminProvisioner;
use Illuminate\Database\Seeder;

/** Platform super admin from SEED_SUPERADMIN_* in .env. Local/testing fall back to a documented demo login (forced password change); production never does. */
class SuperAdminSeeder extends Seeder
{
    public const DEMO_EMAIL = 'superadmin@lab.test';

    public const DEMO_PASSWORD = 'super-admin-demo-123';

    public function run(): void
    {
        $email = (string) env('SEED_SUPERADMIN_EMAIL', '');
        $password = (string) env('SEED_SUPERADMIN_PASSWORD', '');
        $name = (string) (env('SEED_SUPERADMIN_NAME') ?: 'Platform Super Admin');
        $demo = false;

        if ($email === '' || $password === '') {
            if (! app()->environment(['local', 'testing'])) {
                $this->command?->warn('No platform super admin created: set SEED_SUPERADMIN_EMAIL and SEED_SUPERADMIN_PASSWORD (min 12 chars) and re-run, or run `php artisan lab:superadmin`.');

                return;
            }
            [$email, $password, $demo] = [self::DEMO_EMAIL, self::DEMO_PASSWORD, true];
        }
        if (mb_strlen($password) < 12 && ! $demo) {
            $this->command?->warn('SEED_SUPERADMIN_PASSWORD is shorter than 12 characters: super admin not created.');

            return;
        }

        app(SuperAdminProvisioner::class)->provision($name, $email, $password, forceChange: $demo);

        if ($demo) {
            $this->command?->info("Platform super admin (demo fallback, must change password at first login): {$email} / {$password}");
        } else {
            $this->command?->info("Platform super admin ready: {$email} (password from SEED_SUPERADMIN_PASSWORD).");
        }
    }
}
