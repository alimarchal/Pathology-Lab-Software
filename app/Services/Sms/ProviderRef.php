<?php

namespace App\Services\Sms;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * notification_logs has a unique (company, channel, provider_ref). A gateway that repeats an id (a stub, a test mode, a provider that
 * recycles ids) must never turn an accepted message into a server error, so a repeated id gets the log id appended.
 */
class ProviderRef
{
    public static function unique(Model $log, ?string $ref): ?string
    {
        if ($ref === null || $ref === '') {
            return null;
        }

        $ref = mb_substr($ref, 0, 100);
        $taken = DB::table('notification_logs')->where('company_id', $log->company_id)->where('channel', $log->channel)->where('provider_ref', $ref)->where('id', '!=', $log->id)->exists();

        return $taken ? $ref.'~'.substr((string) $log->id, -12) : $ref;
    }
}
