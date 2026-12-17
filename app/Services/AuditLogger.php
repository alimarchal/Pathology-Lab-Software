<?php

namespace App\Services;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Writes append-only rows to audit_logs. Uses the query builder so it joins the caller's transaction and never recurses. */
class AuditLogger
{
    public function record(Model $model, string $event, ?array $old = null, ?array $new = null): void
    {
        $tenant = app(CurrentTenant::class);
        $companyId = $model->getAttribute('company_id') ?? $tenant->companyId();

        if ($companyId === null) {
            return; // platform-level rows without a tenant are not audited here
        }

        $this->write($companyId, $model->getAttribute('branch_id') ?? $tenant->branchId(), $event, $model->getMorphClass(), (int) $model->getKey(), $old, $new);
    }

    public function custom(int $companyId, ?int $branchId, string $event, string $type, int $id, ?array $old = null, ?array $new = null): void
    {
        $this->write($companyId, $branchId, $event, $type, $id, $old, $new);
    }

    private function write(int $companyId, ?int $branchId, string $event, string $type, int $id, ?array $old, ?array $new): void
    {
        $request = app()->bound('request') ? request() : null;
        $ip = $request?->ip();

        DB::table('audit_logs')->insert([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'user_id' => app(CurrentTenant::class)->user()?->getKey(),
            'event' => $event,
            'auditable_type' => $type,
            'auditable_id' => $id,
            'old_values' => $old === null ? null : json_encode($old),
            'new_values' => $new === null ? null : json_encode($new),
            'ip_address' => $ip,
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) ?: null : null,
            'request_id' => $request ? ($request->headers->get('X-Request-Id') ? mb_substr($request->headers->get('X-Request-Id'), 0, 40) : null) : null,
        ]);
    }
}
