<?php

namespace App\Services\Lab;

use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * Domain events (results_verified, patient_merged, ...) are not in audit_logs.event's closed list, so they are stored as event `custom`
 * with the name in new_values.action, the same convention AccessAudit uses.
 */
class LabAudit
{
    public function __construct(private AuditLogger $audit) {}

    /** @param  array<string, mixed>|null  $old  @param  array<string, mixed>|null  $new */
    public function custom(string $companyId, ?string $branchId, string $action, string $type, string $id, ?array $old = null, ?array $new = null): void
    {
        $this->audit->custom($companyId, $branchId, 'custom', $type, $id, $old, ['action' => $action] + ($new ?? []));
    }

    public function record(Model $model, string $event, ?array $old = null, ?array $new = null): void
    {
        $this->audit->record($model, $event, $old, $new);
    }

    public function viewed(Model $model, ?array $context = null): void
    {
        $this->audit->viewed($model, $context);
    }
}
