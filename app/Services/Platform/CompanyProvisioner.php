<?php

namespace App\Services\Platform;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\AuditLogger;
use App\Support\Access\ModuleCatalog;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Platform onboarding of one lab company, shared by the console screen and `php artisan lab:company:create`.
 * ONE transaction: company, first branch, owner (with a generated one-time password that must be replaced at first sign-in),
 * default roles/permissions, plan caps and modules, chart of accounts, optional standard test catalog, and an audit row.
 * Any failure rolls everything back; nothing is half-created. The password is returned once and never stored in clear text or logged.
 */
class CompanyProvisioner
{
    public function __construct(private readonly CreateCompanyWithDefaults $create, private readonly AuditLogger $audit, private readonly CurrentTenant $tenant) {}

    /**
     * @param  array{name: string, slug?: ?string, owner_name: string, owner_email: string, owner_phone?: ?string, branch_name?: ?string, branch_code?: ?string, city?: ?string, timezone?: ?string, currency?: ?string, max_users?: ?int, max_branches?: ?int, enabled_modules?: ?list<string>, seed_catalog?: bool, password?: ?string}  $in
     * @return array{company: Company, branch: Branch, owner: User, temp_password: string, catalog: ?array<string, mixed>}
     */
    public function create(array $in, string $via = 'console'): array
    {
        $password = $in['password'] ?? null ?: Str::password(14, symbols: false);
        $modules = array_key_exists('enabled_modules', $in) ? $in['enabled_modules'] : null;

        if (is_array($modules)) {
            $modules = array_values(array_unique(array_intersect($modules, ModuleCatalog::keys())));
        }

        // A platform admin has no branches of their own, so the branch-write guard would refuse the new company's first records:
        // the onboarding runs as the system (no signed-in user) and the admin is put back before the audit row names them.
        $guard = Auth::guard();
        $actor = $guard->user();
        $detached = $actor !== null && $actor->company_id === null && $guard instanceof SessionGuard;
        if ($detached) {
            $guard->forgetUser();
            // SessionGuard::user() would otherwise reload the admin from the session on the next call; "logged out" for this request only
            // (nothing is written to the session) keeps Auth::user() null until setUser() puts the admin back.
            \Closure::bind(function (): void {
                $this->loggedOut = true;
            }, $guard, $guard::class)();
        }
        $restore = function () use (&$detached, $guard, $actor): void {
            if ($detached) {
                $guard->setUser($actor);
                $detached = false;
            }
        };

        try {
            return DB::transaction(function () use ($in, $password, $modules, $via, $restore) {
                $company = array_filter([
                    'name' => $in['name'], 'slug' => ($in['slug'] ?? null) ?: Str::slug($in['name']), 'city' => $in['city'] ?? null,
                    'timezone' => $in['timezone'] ?? null, 'currency' => $in['currency'] ?? null,
                ], fn ($v) => $v !== null && $v !== '');

                $made = $this->create->handle(
                    $company,
                    ['owner_name' => $in['owner_name'], 'owner_email' => mb_strtolower(trim($in['owner_email'])), 'owner_password' => $password, 'owner_phone' => $in['owner_phone'] ?? null],
                    array_filter(['name' => $in['branch_name'] ?? null, 'code' => $in['branch_code'] ?? null, 'city' => $in['city'] ?? null], fn ($v) => $v !== null && $v !== ''),
                );

                /** @var Company $co */
                $co = $made['company'];
                $co->forceFill(['max_users' => $in['max_users'] ?? null, 'max_branches' => $in['max_branches'] ?? null, 'enabled_modules' => $modules])->save();

                // the first login must replace the generated password; it also expires if nobody signs in
                $made['owner']->forceFill([
                    'must_change_password' => true, 'password_changed_at' => null,
                    'temp_password_expires_at' => now()->addHours((int) config('access.password.temp_password_hours', 72)),
                ])->save();

                $catalog = null;

                if ($in['seed_catalog'] ?? true) {
                    $catalog = $this->tenant->withoutTenancy(fn () => (new TestCatalogSeeder)->seedCompany($co->id));
                    // departments now exist: add their revenue accounts (idempotent), exactly as the demo seeder does
                    app(AccountingProvisioner::class)->provision($co->id);
                }

                $restore();

                $this->audit->custom($co->id, $made['branch']->id, 'custom', 'company', $co->id, null, [
                    'action' => 'company_created', 'via' => $via, 'name' => $co->name, 'slug' => $co->slug, 'owner_email' => $made['owner']->email,
                    'max_users' => $co->max_users, 'max_branches' => $co->max_branches, 'enabled_modules' => $co->enabled_modules, 'catalog_seeded' => $catalog !== null,
                ]);

                return ['company' => $co, 'branch' => $made['branch'], 'owner' => $made['owner'], 'temp_password' => $password, 'catalog' => $catalog];
            });
        } finally {
            $restore();
        }
    }
}
