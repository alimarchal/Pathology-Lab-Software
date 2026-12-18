<?php

namespace App\Console\Commands;

use App\Services\Platform\CompanyProvisioner;
use App\Support\Access\ModuleCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/** Non-interactive onboarding of one lab company (same code path as Platform > New company). The one-time password is printed once. */
class CompanyCreateCommand extends Command
{
    protected $signature = 'lab:company:create
        {--name= : Company (lab) name}
        {--slug= : Web name, letters/digits/dashes (default: from the name)}
        {--owner-name= : Owner full name}
        {--owner-email= : Owner e-mail (the login)}
        {--owner-phone= : Owner mobile number}
        {--branch-name= : First branch name (default: Main Branch)}
        {--branch-code= : First branch code (default: MAIN)}
        {--city=}
        {--timezone= : e.g. Asia/Karachi}
        {--currency= : 3 letters, e.g. PKR}
        {--max-users= : Plan cap on active staff users (omit = unlimited)}
        {--max-branches= : Plan cap on active branches (omit = unlimited)}
        {--modules= : Comma list of plan modules (omit = all). See --list-modules}
        {--no-catalog : Do not seed the standard test catalog}
        {--password= : Use this one-time password instead of generating one (not recommended: it ends up in shell history)}
        {--json : Print the result as JSON}
        {--list-modules : Print the available plan modules and exit}';

    protected $description = 'Create a lab company with its first branch, an owner login (one-time password, must be changed at first sign-in), plan caps and the standard catalog.';

    public function handle(CompanyProvisioner $provisioner): int
    {
        if ($this->option('list-modules')) {
            $this->line(implode(', ', ModuleCatalog::keys()));

            return self::SUCCESS;
        }

        $modules = $this->option('modules') === null ? null : array_values(array_filter(array_map('trim', explode(',', (string) $this->option('modules')))));

        $input = [
            'name' => $this->option('name'), 'slug' => $this->option('slug') ?: null, 'owner_name' => $this->option('owner-name'), 'owner_email' => $this->option('owner-email'),
            'owner_phone' => $this->option('owner-phone'), 'branch_name' => $this->option('branch-name'), 'branch_code' => $this->option('branch-code'), 'city' => $this->option('city'),
            'timezone' => $this->option('timezone'), 'currency' => $this->option('currency') ? strtoupper((string) $this->option('currency')) : null,
            'max_users' => $this->option('max-users') === null ? null : (int) $this->option('max-users'), 'max_branches' => $this->option('max-branches') === null ? null : (int) $this->option('max-branches'),
            'enabled_modules' => $modules,
        ];

        $v = Validator::make($input, [
            'name' => ['required', 'string', 'min:2', 'max:150'], 'slug' => ['nullable', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'max:60'],
            'owner_name' => ['required', 'string', 'min:2', 'max:150'], 'owner_email' => ['required', 'email:rfc', 'max:190'], 'owner_phone' => ['nullable', 'string', 'max:30'],
            'branch_name' => ['nullable', 'string', 'max:120'], 'branch_code' => ['nullable', 'regex:/^[A-Za-z0-9_-]+$/', 'max:20'], 'city' => ['nullable', 'string', 'max:100'],
            'timezone' => ['nullable', 'timezone:all'], 'currency' => ['nullable', 'size:3', 'alpha'],
            'max_users' => ['nullable', 'integer', 'min:1', 'max:100000'], 'max_branches' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'enabled_modules' => ['nullable', 'array'], 'enabled_modules.*' => [Rule::in(ModuleCatalog::keys())],
        ]);

        $slug = $input['slug'] ?: Str::slug((string) $input['name']);
        $v->after(function ($v) use ($input, $slug): void {
            if ($slug !== '' && DB::table('companies')->whereRaw('lower(slug) = ?', [mb_strtolower($slug)])->whereNull('deleted_at')->exists()) {
                $v->errors()->add('slug', 'That slug is already used by another company.');
            }

            if (is_string($input['owner_email']) && DB::table('users')->whereRaw('lower(email) = ?', [mb_strtolower(trim($input['owner_email']))])->exists()) {
                $v->errors()->add('owner_email', 'That e-mail address already has a login.');
            }
        });

        if ($v->fails()) {
            foreach ($v->errors()->all() as $message) {
                $this->error($message);
            }

            return self::INVALID;
        }

        try {
            $made = $provisioner->create(['slug' => $slug, 'password' => $this->option('password') ?: null, 'seed_catalog' => ! $this->option('no-catalog')] + $input, 'cli');
        } catch (Throwable $e) {
            $this->error('Nothing was created: '.$e->getMessage());

            return self::FAILURE;
        }

        $out = ['company_id' => $made['company']->id, 'name' => $made['company']->name, 'slug' => $made['company']->slug, 'branch' => $made['branch']->name,
            'owner_email' => $made['owner']->email, 'temp_password' => $made['temp_password'], 'must_change_password' => true];

        if ($this->option('json')) {
            $this->line((string) json_encode($out, JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("Company \"{$out['name']}\" created (id {$out['company_id']}).");
        $this->line("Owner login : {$out['owner_email']}");
        $this->line("One-time password (shown once, must be changed at first sign-in): {$out['temp_password']}");

        return self::SUCCESS;
    }
}
