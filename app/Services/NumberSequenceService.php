<?php

namespace App\Services;

use App\Models\Branch;
use App\Support\Database\Engine;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Gapless document numbers. The counter row is locked with SELECT ... FOR UPDATE and incremented in the
 * CALLER's transaction: if that transaction rolls back, the increment rolls back with it, so no number is
 * ever skipped, and concurrent callers queue on the row lock so no number is issued twice.
 */
class NumberSequenceService
{
    public function next(string $type, Branch|string|null $branch = null, ?CarbonInterface $at = null, ?string $companyId = null): string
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

        // a branch that was given its own numbering prefix (Access > Branches) prints it in front of every document number, so two
        // branches of one company never hand out the same-looking ORD-/INV- number. Types that already carry the branch code keep their format.
        if ($branchId !== null && ! str_contains($config['prefix'], '{branch}') && ($branchPrefix = trim((string) ($branchModel->numbering_prefix ?? ''))) !== '') {
            $prefix = strtoupper($branchPrefix).'-'.$prefix;
        }

        $row = $this->lockRow($companyId, $branchId, $type, $year) ?? $this->waitForCreators($companyId, $branchId, $type, $year);

        if ($row === null) {
            // First use: create the row; a concurrent creator simply wins and we lock theirs.
            DB::table('number_sequences')->insertOrIgnore([
                'id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'branch_id' => $branchId, 'type' => $type, 'year' => $year,
                'prefix' => $prefix, 'padding' => $config['padding'], 'next_value' => 1,
            ]);
            $row = $this->lockRow($companyId, $branchId, $type, $year);
        }

        DB::table('number_sequences')->forCompany($companyId)->where('id', $row->id)->update(['next_value' => $row->next_value + 1, 'updated_at' => now()]);

        return $row->prefix.str_pad((string) $row->next_value, $row->padding, '0', STR_PAD_LEFT);
    }

    /**
     * A bare counter (no prefix / formatting) on the same locked row mechanism: returns the next integer of (type, year) at company or branch scope.
     * `$start` is only used when the row is created. Like next(), it must run inside the caller's transaction so a rollback gives the number back.
     */
    public function nextCounter(string $type, string $companyId, ?string $branchId, int $year = 0, int $start = 1): int
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('NumberSequenceService::nextCounter() must run inside a DB transaction (gapless numbers).');
        }

        $row = $this->lockRow($companyId, $branchId, $type, $year) ?? $this->waitForCreators($companyId, $branchId, $type, $year);

        if ($row === null) {
            DB::table('number_sequences')->insertOrIgnore([
                'id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'branch_id' => $branchId, 'type' => $type, 'year' => $year,
                'prefix' => '', 'padding' => 1, 'next_value' => max(1, $start),
            ]);
            $row = $this->lockRow($companyId, $branchId, $type, $year);
        }

        DB::table('number_sequences')->forCompany($companyId)->where('id', $row->id)->update(['next_value' => $row->next_value + 1, 'updated_at' => now()]);

        return (int) $row->next_value;
    }

    /** The number nextCounter() would hand out now, without taking it (previews). */
    public function peekCounter(string $type, string $companyId, ?string $branchId, int $year = 0, int $start = 1): int
    {
        $nil = '00000000-0000-0000-0000-000000000000';
        $row = DB::selectOne('SELECT next_value FROM number_sequences WHERE company_id = ? AND '.Engine::optionalId('branch_id')." = COALESCE(?::uuid, '{$nil}'::uuid) AND type = ? AND year = ?", [$companyId, $branchId, $type, $year]);

        return $row === null ? max(1, $start) : (int) $row->next_value;
    }

    /** Move a counter so the next number issued is $next (creates the row when the period has none yet). */
    public function setCounter(string $type, string $companyId, ?string $branchId, int $year, int $next): void
    {
        $this->nextCounter($type, $companyId, $branchId, $year, $next);
        $row = $this->lockRow($companyId, $branchId, $type, $year);
        DB::table('number_sequences')->forCompany($companyId)->where('id', $row->id)->update(['next_value' => max(1, $next), 'updated_at' => now()]);
    }

    /**
     * The first number of a series creates its row. On MariaDB two transactions that create rows side by side can deadlock on the gaps of the
     * unique index, so creators of one company queue here and look again. PostgreSQL has no gap locks.
     */
    private function waitForCreators(string $companyId, ?string $branchId, string $type, int $year): ?object
    {
        if (! Engine::isMariaDb()) {
            return null;
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 31))', ['number-sequences:'.$companyId]);

        return $this->lockRow($companyId, $branchId, $type, $year);
    }

    private function lockRow(string $companyId, ?string $branchId, string $type, int $year): ?object
    {
        $nil = '00000000-0000-0000-0000-000000000000';

        return DB::selectOne(
            'SELECT id, prefix, padding, next_value FROM number_sequences
             WHERE company_id = ? AND '.Engine::optionalId('branch_id')." = COALESCE(?::uuid, '{$nil}'::uuid) AND type = ? AND year = ?
             FOR UPDATE",
            [$companyId, $branchId, $type, $year],
        );
    }
}
