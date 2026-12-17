<?php

namespace App\Models\Platform;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationPreference extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'notification_preferences';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Laravel channel names for the preference channels that exist today (sms / whatsapp are delivered through notification_logs providers). */
    public const CHANNEL_MAP = ['in_app' => 'database', 'email' => 'mail'];

    /**
     * Effective preference channels of a user for an event: stored rows override the event default.
     * Read as the system (the queue worker has no tenant) but strictly by user id.
     *
     * @param  list<string>  $defaults  e.g. ['in_app']
     * @return list<string>
     */
    public static function channelsFor(User $user, string $event, array $defaults = ['in_app']): array
    {
        $rows = static::withoutGlobalScopes()->where('user_id', $user->getKey())->where('event', $event)->pluck('enabled', 'channel');

        $channels = collect($defaults)->reject(fn ($c) => $rows->has($c) && ! $rows[$c]);

        return $channels->merge($rows->filter()->keys())->unique()->values()->all();
    }
}
