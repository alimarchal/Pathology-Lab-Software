<?php

namespace App\Services;

use App\Models\Branch;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Gapless document numbers. The counter row is locked with SELECT ... FOR UPDATE and incremented in the
 * CALLER's transaction: if that transaction rolls back, the increment rolls back with it, so no number is
 * ever skipped, and concurrent callers queue on the row lock so no number is issued twice.
 */
class NumberSequenceService
{
    public function next(string $type, Branch|int|null $branch = null, ?CarbonInterface $at = null, ?int $companyId = null): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('NumberSequenceService::next() must run inside a DB transaction (gapless numbers).');
        }

        $config = config("numbering.types.{$type}") ?? throw new InvalidArgumentException("Unknown number sequence type [{$type}].");
        $tenant = app(CurrentTenant::class);
        $companyId ??= ($branch instanceof Branch ? $branch->company_id : null) ?? $tenant->companyId() ?? throw new LogicException('No company in context for number sequence.');
        $at ??= now();
        $year = $config['yearly'] ? (int) $at->format('Y') : 0;

        $branchId = null;
        $branchCode = '';
        if ($config['scope'] === 'branch') {
            $branchModel = $branch instanceof Branch ? $branch : Branch::withoutGlobalScopes()->where('company_id', $companyId)->find($branch ?? $tenant->branchId());
            $branchModel ?? throw new LogicException("Sequence [{$type}] needs a branch.");
            $branchId = $branchModel->id;
            $branchCode = strtoupper($branchModel->code);
        }

        $prefix = strtr($config['prefix'], ['{yy}' => $at->format('y'), '{branch}' => $branchCode]);

        $row = $this->lockRow($companyId, $branchId, $type, $year);

        if ($row === null) {
            // First use: create the row; a concurrent creator simply wins and we lock theirs.
            DB::table('number_sequences')->insertOrIgnore([
                'company_id' => $companyId, 'branch_id' => $branchId, 'type' => $type, 'year' => $year,
                'prefix' => $prefix, 'padding' => $config['padding'], 'next_value' => 1,
            ]);
            $row = $this->lockRow($companyId, $branchId, $type, $year);
        }

        DB::table('number_sequences')->where('id', $row->id)->update(['next_value' => $row->next_value + 1, 'updated_at' => now()]);

        return $row->prefix.str_pad((string) $row->next_value, $row->padding, '0', STR_PAD_LEFT);
    }

    private function lockRow(int $companyId, ?int $branchId, string $type, int $year): ?object
    {
        return DB::selectOne(
            'SELECT id, prefix, padding, next_value FROM number_sequences
             WHERE company_id = ? AND COALESCE(branch_id, 0) = COALESCE(?, 0) AND type = ? AND year = ?
             FOR UPDATE',
            [$companyId, $branchId, $type, $year],
        );
    }
}
