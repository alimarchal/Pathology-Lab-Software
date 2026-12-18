<?php

use App\Models\Company;
use App\Services\Accounting\ChartSeeder;
use App\Support\Rbac\DefaultRoles;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Existing companies get (1) the insurance permissions on their UNTOUCHED stock roles (a customised role is never overwritten, same rule as every
// earlier permission migration) and (2) the two accounts the module posts to (insurer receivables, contractual adjustments) when they already keep books.
// The module itself stays OFF until the owner switches it on in Settings > Insurance.
return new class extends Migration
{
    public function up(): void
    {
        DefaultRoles::upgradeExisting(null, createMissing: false);

        $tenant = app(CurrentTenant::class);
        $companies = $tenant->withoutTenancy(fn () => Company::query()->orderBy('created_at')->get(['id']));

        foreach ($companies as $company) {
            if (DB::table('accounting_account_roles')->where('company_id', $company->id)->exists()) {
                app(ChartSeeder::class)->seed($company->id);   // additive: only the new accounts and their role mapping are created
            }
        }
    }

    public function down(): void
    {
        // granted permissions and accounts are books of record: never taken back by a rollback
    }
};
