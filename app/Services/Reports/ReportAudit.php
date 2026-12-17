<?php

namespace App\Services\Reports;

use App\Services\AuditLogger;

/**
 * audit_logs.event is a closed list (see the platform migration), so report actions are written as event "custom" with the action name in
 * new_values.action: {"action": "report_finalized", ...context}. Context must never contain PHI values.
 */
class ReportAudit extends AuditLogger
{
    public function custom(string $companyId, ?string $branchId, string $event, string $type, string $id, ?array $old = null, ?array $new = null): void
    {
        parent::custom($companyId, $branchId, 'custom', $type, $id, $old, ['action' => $event] + ($new ?? []));
    }
}
