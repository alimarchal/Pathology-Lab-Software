<?php

namespace App\Services\Messaging\WhatsApp;

use App\Models\Messaging\WhatsAppOptOut;

/** "STOP" registry per company. Numbers are stored as an HMAC + masked form only. */
class OptOuts
{
    public function isOptedOut(string $companyId, string $digits): bool
    {
        return WhatsAppOptOut::query()->where('company_id', $companyId)->where('phone_hash', PhoneNumber::hash($companyId, $digits))->whereNull('resumed_at')->exists();
    }

    public function optOut(string $companyId, string $digits, string $source = 'inbound'): void
    {
        $hash = PhoneNumber::hash($companyId, $digits);
        $row = WhatsAppOptOut::query()->where('phone_hash', $hash)->first();

        if ($row === null) {
            WhatsAppOptOut::query()->create(['company_id' => $companyId, 'phone_hash' => $hash, 'phone_masked' => PhoneNumber::mask($digits), 'source' => $source, 'opted_out_at' => now()]);

            return;
        }

        if ($row->resumed_at !== null) {
            $row->forceFill(['resumed_at' => null, 'opted_out_at' => now(), 'source' => $source])->save();
        }
    }

    public function resume(string $companyId, string $digits): void
    {
        WhatsAppOptOut::query()->where('phone_hash', PhoneNumber::hash($companyId, $digits))->whereNull('resumed_at')->update(['resumed_at' => now()]);
    }

    /** Is this inbound text an opt-out ("STOP") or opt-in ("START") keyword? Returns 'out', 'in' or null. */
    public function keyword(?string $text): ?string
    {
        $t = mb_strtoupper(trim(preg_replace('/[\p{P}\p{S}]+/u', ' ', (string) $text) ?? ''));
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;

        if ($t === '') {
            return null;
        }

        if (in_array($t, array_map('mb_strtoupper', (array) config('whatsapp.opt_out_keywords')), true)) {
            return 'out';
        }

        return in_array($t, array_map('mb_strtoupper', (array) config('whatsapp.opt_in_keywords')), true) ? 'in' : null;
    }
}
