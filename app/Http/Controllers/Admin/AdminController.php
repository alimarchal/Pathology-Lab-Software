<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Concerns\Auditable;
use App\Services\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Base of the back-office JSON API (`/admin/api/...`): `{data, message}` envelopes, tenant helpers, audit of models that do not self-audit. */
abstract class AdminController extends Controller
{
    protected function companyId(): string
    {
        return (string) app(CurrentTenant::class)->companyId();
    }

    protected function perPage(Request $request, int $default = 25): int
    {
        return max(1, min((int) $request->integer('per_page', $default), 100));
    }

    /** @param  array<string, mixed>  $data */
    protected function ok(string $message, array $data = [], int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $data], $status);
    }

    /** Models without the Auditable trait still get created/updated/deleted rows in audit_logs. */
    protected function audit(Model $model, string $event, ?array $old = null, ?array $new = null): void
    {
        if (in_array(Auditable::class, class_uses_recursive($model), true)) {
            return;
        }

        app(AuditLogger::class)->record($model, $event, $old === null ? null : $this->clean($old), $new === null ? null : $this->clean($new));
    }

    /** Domain event that is not a plain row change (sign-off, key rotation, receipt). Stored as event `custom`, name in new_values.action. */
    protected function auditAction(string $action, string $type, string $id, ?string $branchId = null, array $extra = []): void
    {
        app(AuditLogger::class)->custom($this->companyId(), $branchId, 'custom', $type, $id, null, ['action' => $action] + $extra);
    }

    /** @param  array<string, mixed>  $values */
    private function clean(array $values): array
    {
        unset($values['updated_at'], $values['created_at'], $values['password'], $values['api_secret']);

        return $values;
    }

    /** A unique index (case-insensitive code, one default list ...) said no: report it on the form, not as a 500. */
    protected function uniqueViolation(UniqueConstraintViolationException $e, string $field = 'code'): never
    {
        throw ValidationException::withMessages([$field => ['That value is already in use. Pick a different one.']]);
    }
}
