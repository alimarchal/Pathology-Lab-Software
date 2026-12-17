<?php

namespace App\Services\Access;

use App\Services\AuditLogger;
use App\Support\Tenancy\CurrentTenant;

/**
 * Access-control changes are written to the immutable audit log as event `custom` with new_values.action naming what happened
 * (the audit_logs.event CHECK is a closed list). Never pass secrets (passwords, tokens, 2FA material) in $old/$new.
 */
class AccessAudit
{
    public function __construct(private readonly AuditLogger $audit, private readonly CurrentTenant $tenant) {}

    /** @param  array<string, mixed>|null  $old */
    public function log(string $action, string $type, string $id, ?array $old = null, array $new = [], ?string $companyId = null): void
    {
        $companyId ??= $this->tenant->companyId();

        if ($companyId === null) {
            return;
        }

        $this->audit->custom($companyId, $this->tenant->branchId(), 'custom', $type, $id, $old, ['action' => $action] + $new);
    }
}
