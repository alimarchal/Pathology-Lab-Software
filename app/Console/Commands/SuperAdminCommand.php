<?php

namespace App\Console\Commands;

use App\Support\Platform\SuperAdminProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/** Create (or reset) the platform super admin. The password is never printed. */
class SuperAdminCommand extends Command
{
    protected $signature = 'lab:superadmin {--name=Platform Super Admin} {--email=} {--password= : Avoid: ends up in shell history; omit to be asked}';

    protected $description = 'Create or update the platform super admin (no company; can enter any company, manage plans, companies and users). Idempotent by e-mail.';

    public function handle(SuperAdminProvisioner $provisioner): int
    {
        $email = $this->option('email') ?: $this->ask('E-mail');
        $password = $this->option('password') ?: $this->secret('Password (min 12 characters)');

        $v = Validator::make(['email' => $email, 'password' => $password, 'name' => $this->option('name')], [
            'name' => ['required', 'string', 'max:150'], 'email' => ['required', 'email:rfc', 'max:190'], 'password' => ['required', Password::min(12)],
        ]);
        if ($v->fails()) {
            foreach ($v->errors()->all() as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }

        try {
            $r = $provisioner->provision((string) $this->option('name'), (string) $email, (string) $password);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(($r['created'] ? 'Created' : 'Updated').' platform super admin '.$r['user']->email.'. Sign in at /login.');

        return self::SUCCESS;
    }
}
