<?php

namespace App\Services\Accounting;

use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * Tamper-evident SHA-256 chain over the posted entries of a company. Every entry is sealed when it is posted: its hash covers the hash of
 * the entry before it and everything about the entry that can never change (header + lines; the reversal bookkeeping is left out).
 * Someone who edits a row behind the application's back, disables a trigger or removes an entry breaks the chain from that entry on,
 * and `accounting:verify-ledger` names it. The head (last sequence + hash) is kept in accounting_ledger_heads, so removing the newest
 * entries is detected too, unless the attacker also rewrites the head: note the head hash outside the database to be sure.
 */
class LedgerChainService
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Start of every transaction that may post (a bill, a payment, a stock issue, closing a shift ...): take the chain head BEFORE any document
     * number or row. A bill posts its invoice and then takes a receipt number; a payment that took its receipt number first would wait for the
     * chain head while the bill waits for the number. Nothing happens while the company has no chart of accounts.
     */
    public function queue(?string $companyId = null): void
    {
        $companyId ??= app(CurrentTenant::class)->companyId();

        if ($companyId !== null && app(AccountRoles::class)->active($companyId)) {
            $this->lockHead($companyId);
        }
    }

    /** Lock the company's chain head. Call this FIRST in every posting transaction: postings queue here, in one order, so locks never cycle. */
    public function lockHead(string $companyId): object
    {
        DB::statement('INSERT INTO accounting_ledger_heads (company_id, last_seq, last_hash) VALUES (?, 0, ?) ON CONFLICT (company_id) DO NOTHING', [$companyId, self::GENESIS]);

        $head = DB::selectOne('SELECT last_seq, last_hash, hmac_from_seq FROM accounting_ledger_heads WHERE company_id = ? FOR UPDATE', [$companyId]);

        // the first posting after an HMAC key is configured starts the HMAC-sealed part of this company's chain; earlier entries keep their SHA-256 seal
        if ($head->hmac_from_seq === null && $this->key() !== null) {
            $head->hmac_from_seq = (int) $head->last_seq + 1;
            DB::table('accounting_ledger_heads')->where('company_id', $companyId)->update(['hmac_from_seq' => $head->hmac_from_seq]);
        }

        return $head;
    }

    private function key(): ?string
    {
        $key = (string) config('accounting.ledger_hmac_key');

        return $key === '' ? null : $key;
    }

    /** Whether the entry at $seq is sealed with the HMAC (true) or plain SHA-256 (false). */
    public function sealedWithHmac(object $head, int $seq): bool
    {
        return $head->hmac_from_seq !== null && $seq >= (int) $head->hmac_from_seq;
    }

    public function advance(string $companyId, int $seq, string $hash): void
    {
        DB::table('accounting_ledger_heads')->where('company_id', $companyId)->update(['last_seq' => $seq, 'last_hash' => $hash, 'updated_at' => now()]);
    }

    /**
     * @param  object|array<string, mixed>  $entry  header row (stdClass or array)
     * @param  iterable<object|array<string, mixed>>  $lines  ordered by line_no
     */
    public function hash(object|array $entry, iterable $lines, string $previous, bool $hmac = false): string
    {
        $e = (array) $entry;
        $t = fn (mixed $v): string => $v === null ? '' : (string) $v;
        $day = fn (mixed $v): string => $v === null ? '' : substr((string) $v, 0, 10);
        $cents = fn (mixed $v): int => Money::cents($t($v) === '' ? '0' : $t($v));

        $payload = [
            $t($e['company_id']), $t($e['branch_id']), $t($e['voucher_type_id']), $t($e['voucher_number']), $day($e['entry_date']), $t($e['entry_kind']),
            $t($e['reference']), $t($e['description']), $t($e['source_type']), $t($e['source_id']), $t($e['source_event']), $t($e['reversal_of_id']), $t($e['accounting_period_id']),
            array_map(function ($line) use ($t, $cents) {
                $l = (array) $line;

                return [(int) $l['line_no'], $t($l['account_id']), $t($l['branch_id']), $t($l['department_id']), $t($l['party_id']), $t($l['ref_type']), $t($l['ref_id']),
                    $cents($l['debit']), $cents($l['credit']), $t($l['description'])];
            }, is_array($lines) ? $lines : iterator_to_array($lines, false)),
        ];

        $data = $previous.'|'.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if ($hmac) {
            $key = $this->key();

            return $key === null ? '' : hash_hmac('sha256', $data, $key); // '' never equals a stored hash: reported as a problem, not accepted
        }

        return hash('sha256', $data);
    }

    /**
     * Check the whole chain of a company (streams in chunks, constant memory).
     *
     * @return array{checked: int, head_seq: int, head_hash: string|null, problems: list<string>}
     */
    public function verify(string $companyId, int $chunk = 500): array
    {
        $problems = [];
        $checked = 0;
        $previousHash = self::GENESIS;
        $expectedSeq = 1;
        $after = 0;
        $head = DB::table('accounting_ledger_heads')->where('company_id', $companyId)->first();
        $hmacMissing = false;

        while (true) {
            $entries = DB::table('accounting_journal_entries')->where('company_id', $companyId)->where('chain_seq', '>', $after)->orderBy('chain_seq')->limit($chunk)->get();
            if ($entries->isEmpty()) {
                break;
            }

            $lines = DB::table('accounting_journal_entry_lines')->where('company_id', $companyId)->whereIn('journal_entry_id', $entries->pluck('id'))
                ->orderBy('journal_entry_id')->orderBy('line_no')->get()->groupBy('journal_entry_id');

            foreach ($entries as $row) {
                $label = ($row->voucher_number ?? '#'.$row->id).' (chain '.$row->chain_seq.')';
                $own = $lines->get($row->id, collect());

                if ((int) $row->chain_seq !== $expectedSeq) {
                    $problems[] = "Missing entries before {$label}: expected chain {$expectedSeq}.";
                    $expectedSeq = (int) $row->chain_seq;
                }
                if ($row->previous_hash !== $previousHash) {
                    $problems[] = "{$label} is not linked to the entry before it.";
                }
                $hmac = $head !== null && $this->sealedWithHmac($head, (int) $row->chain_seq);
                if ($hmac && $this->key() === null) {
                    $hmacMissing = true;
                } elseif (! hash_equals((string) $row->entry_hash, $this->hash($row, $own->all(), (string) $row->previous_hash, $hmac))) {
                    $problems[] = "{$label} has been changed since it was posted.";
                }
                if ($own->count() < 2 || $own->sum(fn ($l) => Money::cents($l->debit)) !== $own->sum(fn ($l) => Money::cents($l->credit))) {
                    $problems[] = "{$label} is not balanced.";
                }

                $previousHash = (string) $row->entry_hash;
                $expectedSeq = (int) $row->chain_seq + 1;
                $after = (int) $row->chain_seq;
                $checked++;
            }
        }

        if ($hmacMissing) {
            $problems[] = 'Entries sealed with the ledger HMAC key cannot be verified: ACCOUNTING_LEDGER_HMAC_KEY is not set.';
        }
        if ($head !== null && ((int) $head->last_seq !== $after || ($checked > 0 && $head->last_hash !== $previousHash))) {
            $problems[] = "The chain head (seq {$head->last_seq}) does not match the newest entry (seq {$after}): entries were removed or the head was changed.";
        }

        $loose = DB::table('accounting_journal_entries')->where('company_id', $companyId)->where('status', 'posted')->whereNull('chain_seq')->count();
        if ($loose > 0) {
            $problems[] = "{$loose} posted entries are not in the hash chain.";
        }

        return ['checked' => $checked, 'head_seq' => $after, 'head_hash' => $checked > 0 ? $previousHash : null, 'problems' => $problems];
    }
}
