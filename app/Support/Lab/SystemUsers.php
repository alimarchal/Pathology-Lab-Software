<?php

namespace App\Support\Lab;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The non-human "Analyzer interface" user of a company. Rows written by instruments still need a real user id for entered_by / verified_by
 * (composite FKs); this account is inactive, has an unusable random password and no role, so nobody can sign in with it.
 */
final class SystemUsers
{
    public static function analyzer(string $companyId): string
    {
        $email = "analyzer+{$companyId}@system.invalid";

        $id = DB::table('users')->forCompany($companyId)->where('email', $email)->value('id');
        if ($id !== null) {
            return $id;
        }

        $id = Str::uuid7()->toString();
        DB::table('users')->insertOrIgnore([
            'id' => $id, 'name' => 'Analyzer interface', 'email' => $email, 'password' => bcrypt(Str::random(64)), 'company_id' => $companyId,
            'is_active' => false, 'account_type' => 'staff', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('users')->forCompany($companyId)->where('email', $email)->value('id');
    }
}
