<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY way a platform admin (users.company_id NULL) gets tenant data: they explicitly enter one company for the
 * session ("acting company"), the entry/exit is written to audit_logs, and every query is then scoped to that company.
 * Without it a platform admin sees no tenant rows at all.
 */
class ActAsCompany
{
    public const SESSION_KEY = 'acting_company_id';

    public function __construct(private AuditLogger $audit, private CurrentTenant $tenant) {}

    public function enter(User $admin, Company $company, Session $session): void
    {
        $this->assertPlatformAdmin($admin);

        if (! $company->is_active) {
            throw new AuthorizationException('Company is not active.');
        }

        DB::transaction(function () use ($admin, $company, $session): void {
            $this->audit->custom($company->id, null, 'acting_company', $admin->getMorphClass(), $admin->id, null, ['action' => 'enter']);
            $session->put(self::SESSION_KEY, $company->id);
            $session->forget('current_branch_id');
        });

        $this->tenant->setActingCompanyId($company->id);
    }

    public function leave(User $admin, Session $session): void
    {
        $this->assertPlatformAdmin($admin);

        $companyId = $session->get(self::SESSION_KEY);

        if (is_string($companyId)) {
            $this->audit->custom($companyId, null, 'acting_company', $admin->getMorphClass(), $admin->id, null, ['action' => 'leave']);
        }

        $session->forget([self::SESSION_KEY, 'current_branch_id']);
        $this->tenant->setActingCompanyId(null);
    }

    private function assertPlatformAdmin(User $user): void
    {
        if (! $user->isPlatformAdmin()) {
            throw new AuthorizationException('Only platform administrators can act on behalf of a company.');
        }
    }
}
