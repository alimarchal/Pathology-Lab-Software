<?php

namespace App\Models\Concerns;

use App\Services\AuditLogger;

/**
 * Writes created/updated/deleted/restored events to audit_logs inside the current transaction.
 * Add `protected array $auditExclude = [...]` to keep noisy or secret columns out of the log.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn ($model) => app(AuditLogger::class)->record($model, 'created', null, $model->auditValues($model->getAttributes())));

        static::updated(function ($model): void {
            $changes = $model->getChanges();
            unset($changes['updated_at']);

            if ($changes === []) {
                return;
            }

            // restore() saves deleted_at = NULL and then fires "restored": log it once, as "restored"
            if (array_key_exists('deleted_at', $changes) && $changes['deleted_at'] === null && count($changes) === 1) {
                return;
            }

            $old = array_intersect_key($model->getOriginal(), $changes);
            app(AuditLogger::class)->record($model, 'updated', $model->auditValues($old), $model->auditValues($changes));
        });

        static::deleted(fn ($model) => app(AuditLogger::class)->record($model, 'deleted', $model->auditValues($model->getOriginal()), null));

        if (method_exists(static::class, 'restored')) {
            static::restored(fn ($model) => app(AuditLogger::class)->record($model, 'restored', null, null));
        }
    }

    /** @param  array<string, mixed>  $values */
    public function auditValues(array $values): array
    {
        return array_diff_key($values, array_flip(array_merge(['updated_at', 'remember_token', 'password'], $this->auditExclude ?? [])));
    }
}
