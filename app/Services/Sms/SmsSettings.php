<?php

namespace App\Services\Sms;

use App\Models\Platform\Setting;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/** Per-company SMS choices (stored in `settings`, group sms). Credentials and the gateway URL are never here: they live in .env only. */
class SmsSettings
{
    public const SENDER_RULE = '/^[A-Za-z0-9 ._-]{3,15}$/';

    public function enabled(?string $companyId = null): bool
    {
        return (bool) $this->read($companyId, 'sms.enabled', true);
    }

    /** Sender id / mask shown to the patient: the company's own, else SMS_SENDER, else null (the gateway default). */
    public function sender(?string $companyId = null): ?string
    {
        $own = $this->read($companyId, 'sms.sender_id', null);

        return is_string($own) && $own !== '' ? $own : (config('sms.sender') ?: null);
    }

    public function ownSender(?string $companyId = null): ?string
    {
        $own = $this->read($companyId, 'sms.sender_id', null);

        return is_string($own) && $own !== '' ? $own : null;
    }

    /** @return array<string, array<string, string>> only the overrides: locale => template => text */
    public function templateOverrides(?string $companyId = null): array
    {
        $v = $this->read($companyId, 'sms.templates', []);

        return is_array($v) ? $v : [];
    }

    public function save(?string $sender, bool $enabled, array $templates): void
    {
        $tenant = app(CurrentTenant::class);

        // company-wide rows: without runAs(.., null) the current branch would be stamped on them and the company value would never be found
        $tenant->runAs((string) $tenant->companyId(), null, function () use ($sender, $enabled, $templates): void {
            Setting::put('sms', 'sms.sender_id', (string) $sender); // the column is NOT NULL: '' means "use SMS_SENDER"
            Setting::put('sms', 'sms.enabled', $enabled);
            Setting::put('sms', 'sms.templates', $templates);
        });
    }

    private function read(?string $companyId, string $key, mixed $default): mixed
    {
        if ($companyId === null) {
            return Setting::lookup($key, $default);
        }

        $row = DB::table('settings')->where('company_id', $companyId)->whereNull('branch_id')->where('key', $key)->value('value');

        return $row === null ? $default : (json_decode((string) $row, true) ?? $default);
    }
}
