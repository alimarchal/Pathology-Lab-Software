<?php

namespace App\Services\Sms;

use App\Support\Security\BlindIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** SMS "stop" list per company. A number is kept only as a keyed HMAC and a masked form. */
class SmsOptOuts
{
    public static function hash(string $companyId, string $digits): string
    {
        return hash_hmac('sha256', $companyId.'|sms|'.$digits, BlindIndex::key());
    }

    public function isOptedOut(string $companyId, string $digits): bool
    {
        return DB::table('sms_opt_outs')->where('company_id', $companyId)->where('phone_hash', self::hash($companyId, $digits))->whereNull('resumed_at')->exists();
    }

    public function optOut(string $companyId, string $digits, string $source = 'staff'): void
    {
        $hash = self::hash($companyId, $digits);
        $row = DB::table('sms_opt_outs')->where('company_id', $companyId)->where('phone_hash', $hash)->first();

        if ($row === null) {
            DB::table('sms_opt_outs')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'phone_hash' => $hash, 'phone_masked' => SmsNumber::mask($digits), 'source' => $source, 'opted_out_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        } elseif ($row->resumed_at !== null) {
            DB::table('sms_opt_outs')->forCompany($companyId)->where('id', $row->id)->update(['resumed_at' => null, 'opted_out_at' => now(), 'source' => $source, 'updated_at' => now()]);
        }
    }

    public function resume(string $companyId, string $id): bool
    {
        return DB::table('sms_opt_outs')->where('company_id', $companyId)->where('id', $id)->whereNull('resumed_at')->update(['resumed_at' => now(), 'updated_at' => now()]) > 0;
    }

    /** @return list<object{id: string, phone_masked: string, source: string, opted_out_at: string}> */
    public function active(string $companyId, int $limit = 100): array
    {
        return DB::table('sms_opt_outs')->where('company_id', $companyId)->whereNull('resumed_at')->orderByDesc('opted_out_at')->limit($limit)->get(['id', 'phone_masked', 'source', 'opted_out_at'])->all();
    }
}
