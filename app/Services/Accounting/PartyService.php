<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Sub-ledger parties: one accounting_parties row per patient / corporate client / supplier / referrer, created on first posting. */
class PartyService
{
    private const COLUMNS = ['patient' => 'patient_id', 'corporate' => 'corporate_client_id', 'supplier' => 'supplier_id', 'referrer' => 'referrer_id', 'insurer' => 'insurer_id'];

    /** @var array<string, string> */
    private array $cache = [];

    public function forEntity(string $companyId, string $type, string $entityId): string
    {
        $column = self::COLUMNS[$type] ?? throw new AccountingException("Unknown party type [{$type}].", 'party_type');
        $key = "{$companyId}|{$type}|{$entityId}";

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $find = fn () => DB::table('accounting_parties')->where('company_id', $companyId)->where($column, $entityId)->value('id');
        $id = $find();

        if ($id === null) {
            // the composite FK rejects an entity of another company
            DB::table('accounting_parties')->insertOrIgnore(['id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'party_type' => $type, $column => $entityId, 'created_at' => now()]);
            $id = $find();
        }

        return $this->cache[$key] = $id;
    }
}
