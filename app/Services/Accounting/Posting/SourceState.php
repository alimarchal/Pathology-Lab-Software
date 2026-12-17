<?php

namespace App\Services\Accounting\Posting;

/**
 * What the ledger SHOULD say about one source document right now. The engine compares it with what the ledger already says and posts only the
 * difference, so every sync is idempotent and a changed or voided document is corrected by a new entry (never by editing an old one).
 */
final class SourceState
{
    /** @var array<string, array{account_id: string, branch_id: string, department_id: ?string, party_id: ?string, ref_type: ?string, ref_id: ?string, cents: int}> */
    private array $lines = [];

    public function __construct(
        public readonly string $branchId,
        public readonly string $date,
        public readonly string $voucherType,
        public readonly string $initialEvent,
        public readonly string $description,
        public readonly ?string $reference = null,
        public readonly bool $keepAsIs = false,
    ) {}

    /** Signed cents: positive = debit, negative = credit. Lines with the same dimensions are merged. */
    public function add(string $accountId, int $cents, ?string $branchId = null, ?string $departmentId = null, ?string $partyId = null, ?string $refType = null, ?string $refId = null): self
    {
        if ($cents === 0) {
            return $this;
        }

        $branchId ??= $this->branchId;
        $key = implode('|', [$accountId, $branchId, $departmentId, $partyId, $refType, $refId]);
        $this->lines[$key] = ['account_id' => $accountId, 'branch_id' => $branchId, 'department_id' => $departmentId, 'party_id' => $partyId, 'ref_type' => $refType, 'ref_id' => $refId,
            'cents' => ($this->lines[$key]['cents'] ?? 0) + $cents];

        return $this;
    }

    /** @return array<string, array<string, mixed>> */
    public function lines(): array
    {
        return $this->lines;
    }
}
