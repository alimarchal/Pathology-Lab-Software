<?php

namespace Database\Seeders;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Company;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Insurance\InsuranceSeeder;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;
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
        app(AccountingProvisioner::class)->provision($company->id);

        // the demo lab uses Insurance & Claims (off for every other lab by default): a few clearly-labelled sample insurers so screens are not empty
        app(InsuranceSeeder::class)->seedDemo($company->id);
    }
}
