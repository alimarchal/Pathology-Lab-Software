<?php

use App\Models\Company;
use App\Services\Accounting\AccountingProvisioner;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// Companies created before onboarding seeded the books have 0 accounts, so the auto-poster skipped them. Give every such company its chart of
// accounts, role mapping and current period, then post what already exists (idempotent: companies that already have a chart are untouched).
return new class extends Migration
{
    public function up(): void
    {
        $tenant = app(CurrentTenant::class);
        $companies = $tenant->withoutTenancy(fn () => Company::query()->orderBy('created_at')->get(['id', 'slug']));

        foreach ($companies as $company) {
            if (DB::table('accounting_account_roles')->where('company_id', $company->id)->exists()) {
                continue;
            }

            app(AccountingProvisioner::class)->provision($company->id);
            Artisan::call('accounting:backfill', ['company' => $company->id]);
        }
    }

    public function down(): void
    {
        // the chart and any postings are books of record: never removed by a rollback
    }
};
