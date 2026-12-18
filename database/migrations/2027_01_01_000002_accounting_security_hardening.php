<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

// Security review 2 (accounting):
//  - accounting_ledger_heads.hmac_from_seq: the first chain entry sealed with the optional HMAC key (NULL = plain SHA-256, as before);
//  - bank account numbers / IBANs are encrypted at rest (the columns become text; existing plaintext rows are encrypted here);
//  - the new accounting.payments_void permission reaches stock Accountant / Owner roles that are still untouched (customised roles are never overwritten).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE accounting_ledger_heads ADD COLUMN IF NOT EXISTS hmac_from_seq bigint');
        DB::unprepared('ALTER TABLE accounting_bank_accounts ALTER COLUMN account_no TYPE text, ALTER COLUMN iban TYPE text');

        foreach (DB::table('accounting_bank_accounts')->get(['id', 'account_no', 'iban']) as $row) {
            DB::table('accounting_bank_accounts')->where('id', $row->id)->update([
                'account_no' => $this->seal($row->account_no), 'iban' => $this->seal($row->iban),
            ]);
        }

        DefaultRoles::upgradeExisting(null, createMissing: false);
    }

    public function down(): void
    {
        foreach (DB::table('accounting_bank_accounts')->get(['id', 'account_no', 'iban']) as $row) {
            DB::table('accounting_bank_accounts')->where('id', $row->id)->update([
                'account_no' => $this->open($row->account_no), 'iban' => $this->open($row->iban),
            ]);
        }
        DB::unprepared('ALTER TABLE accounting_bank_accounts ALTER COLUMN account_no TYPE varchar(40), ALTER COLUMN iban TYPE varchar(34)');
        DB::unprepared('ALTER TABLE accounting_ledger_heads DROP COLUMN IF EXISTS hmac_from_seq');
    }

    private function seal(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        try {
            Crypt::decryptString($value);

            return $value; // already encrypted (re-run)
        } catch (DecryptException) {
            return Crypt::encryptString($value);
        }
    }

    private function open(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }
};
