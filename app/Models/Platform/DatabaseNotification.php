<?php

namespace App\Models\Platform;

use App\Exceptions\TenantViolationException;
use App\Models\Scopes\CompanyScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Notifications\DatabaseNotification as BaseDatabaseNotification;
use Illuminate\Support\Str;

/**
 * Stored notification row (Laravel database channel) with tenant columns and a uuid v7 key.
 * company_id/branch_id are taken from the recipient, so a notification can never be filed under another company; reads are
 * company-scoped and fail closed like every other tenant model.
 */
class DatabaseNotification extends BaseDatabaseNotification
{
    use MassPrunable;

    protected $table = 'notifications';

    protected static function booted(): void
    {
        static::addGlobalScope(new CompanyScope);

        static::creating(function (self $notification): void {
            // Laravel hands out a random v4 id; keep the time-ordered v7 convention used by every other key.
            if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7/', (string) $notification->id)) {
                $notification->id = Str::uuid7()->toString();
            }

            $recipient = $notification->notifiable;
            $companyId = $recipient?->company_id ?? app(CurrentTenant::class)->companyId();

            if ($companyId === null) {
                throw new TenantViolationException('Stored notifications need a recipient that belongs to a company.');
            }

            $notification->company_id ??= $companyId;

            if ((string) $notification->company_id !== (string) $companyId) {
                throw new TenantViolationException('Cannot notify a user of another company.');
            }

            if ($notification->branch_id === null) {
                $notification->branch_id = $recipient?->default_branch_id;
            }
        });
    }

    /** Unread count for the bell badge: one index scan (notifications_unread_idx). */
    public static function unreadCountFor(string $userId): int
    {
        return static::query()->where('notifiable_id', $userId)->whereNull('read_at')->count();
    }

    /** Read notifications older than the retention window are deleted by `model:prune` (scheduled daily). */
    public function prunable()
    {
        return static::withoutGlobalScopes()->whereNotNull('read_at')
            ->where('read_at', '<', now()->subDays((int) config('lab.notification_retention_days', 90)));
    }
}
