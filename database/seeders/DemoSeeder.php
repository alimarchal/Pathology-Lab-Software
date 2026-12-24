<?php

namespace Database\Seeders;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Company;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Insurance\InsuranceSeeder;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Local/testing demo: "Demo Lab" with a main branch, the default roles, an Owner login and the standard test catalog.
 * Refuses to run anywhere else. Idempotent. Credentials are documented in README.md (demo only, never use in production).
 */
class DemoSeeder extends Seeder
{
    public const OWNER_EMAIL = 'owner@demo-lab.test';

    public const OWNER_PASSWORD = 'demo-password-123';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoSeeder runs only in the local or testing environment.');
        }

        $tenant = app(CurrentTenant::class);

        $company = $tenant->withoutTenancy(fn () => Company::query()->where('slug', 'demo-lab')->first());

        if ($company === null) {
            $company = app(CreateCompanyWithDefaults::class)->handle(
                ['name' => 'Demo Lab', 'slug' => 'demo-lab'],
                ['owner_name' => 'Demo Owner', 'owner_email' => self::OWNER_EMAIL, 'owner_password' => self::OWNER_PASSWORD],
            )['company'];
        }

        (new TestCatalogSeeder)->seedCompany($company->id);

        // departments now exist: add their revenue accounts (and, for a pre-existing demo company, the chart itself). Idempotent.
        self::provisionBooks((string) $company->id);

        // the demo lab uses Insurance & Claims (off for every other lab by default): a few clearly-labelled sample insurers so screens are not empty
        app(InsuranceSeeder::class)->seedDemo($company->id);
    }

    /** Chart of accounts, but only while a branch or department still lacks its account: each provisioning grants the role permissions anew and audits it. */
    public static function provisionBooks(string $companyId): void
    {
        $missing = fn (string $table, string $column) => DB::table("{$table} as x")->where('x.company_id', $companyId)->whereNull('x.deleted_at')
            ->whereNotExists(fn ($q) => $q->from('accounting_chart_of_accounts as a')->whereColumn('a.company_id', 'x.company_id')->whereColumn("a.{$column}", 'x.id'))->exists();

        if ($missing('branches', 'branch_id') || $missing('departments', 'department_id')) {
            app(AccountingProvisioner::class)->provision($companyId);
        }
    }
}
