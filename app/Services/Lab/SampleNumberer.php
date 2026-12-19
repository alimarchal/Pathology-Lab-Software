<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Branch;
use App\Services\NumberSequenceService;
use App\Support\Lab\SampleNumbering;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Tube numbers. The lab's rule lives in the `samples.numbering` setting (company default, optional per-branch override); the running number comes from
 * the locked number_sequences row inside the caller's transaction, so concurrent collection desks never share a number and a rolled-back order gives its number back.
 */
class SampleNumberer
{
    public const KEY = 'samples.numbering';

    /** @var array<string, string> */
    private array $tz = [];

    public function __construct(private NumberSequenceService $sequences) {}

    /** The rule stored at exactly this scope (null branch = company default), or null when there is none. @return array<string, mixed>|null */
    public function stored(string $companyId, ?string $branchId): ?array
    {
        $row = DB::table('settings')->where('company_id', $companyId)->where('key', self::KEY)
            ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId))->value('value');

        return $row === null ? null : SampleNumbering::normalize((array) json_decode((string) $row, true));
    }

    /** The rule in force for a branch: its own override, else the company default, else the stock format. @return array<string, mixed> */
    public function settings(string $companyId, ?string $branchId): array
    {
        return ($branchId !== null ? $this->stored($companyId, $branchId) : null) ?? $this->stored($companyId, null) ?? SampleNumbering::normalize([]);
    }

    public function mode(string $companyId, ?string $branchId): string
    {
        return (string) $this->settings($companyId, $branchId)['mode'];
    }

    /** @param  array<string, mixed>  $s  normalized settings; null removes a branch override */
    public function save(string $companyId, ?string $branchId, ?array $s): void
    {
        $scope = DB::table('settings')->where('company_id', $companyId)->where('key', self::KEY)->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId));

        if ($s === null) {
            $scope->delete();

            return;
        }

        $value = json_encode($s);

        if ((clone $scope)->exists()) {
            $scope->update(['value' => $value, 'updated_at' => now()]);
        } else {
            DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'company_id' => $companyId, 'branch_id' => $branchId, 'group' => 'samples', 'key' => self::KEY, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function timezone(string $companyId): string
    {
        return $this->tz[$companyId] ??= (string) (DB::table('companies')->where('id', $companyId)->value('timezone') ?: 'UTC');
    }

    /** The number of the next tube of this branch (and sample type). Must run inside a transaction. */
    public function generate(string $branchId, ?string $sampleTypeId = null, ?CarbonInterface $at = null, ?string $companyId = null): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('SampleNumberer::generate() must run inside a DB transaction (gapless numbers).');
        }

        $branch = $this->branch($branchId, $companyId);
        $companyId = (string) $branch->company_id;
        $s = $this->settings($companyId, $branchId);
        $local = ($at ?? now())->copy()->setTimezone($this->timezone($companyId));
        [$type, $year] = SampleNumbering::counterKey($s['reset'], $local);
        // a format without {BRANCH} cannot tell branches apart, so one counter serves the whole company
        $scope = str_contains($s['format'], '{BRANCH}') ? $branchId : null;
        $prefix = $this->typePrefix($s, $sampleTypeId);

        // a hand-typed or pre-printed number can already hold the value the counter reaches: skip it rather than fail
        for ($i = 0; $i < 200; $i++) {
            $n = $this->sequences->nextCounter($type, $companyId, $scope, $year, (int) $s['start']);
            $code = SampleNumbering::render($s['format'], (string) $branch->code, $local, $n, $prefix);

            if (! DB::table('samples')->where('company_id', $companyId)->where('barcode', $code)->exists()) {
                return $code;
            }
        }

        throw new LabRuleViolation('Could not find a free tube number: check the numbering format in Settings > Sample numbering.', 'barcode_exhausted', 409);
    }

    /** @param  array<string, mixed>  $s */
    private function typePrefix(array $s, ?string $sampleTypeId): string
    {
        return $s['use_type_prefix'] && $sampleTypeId !== null ? (string) ($s['type_prefixes'][$sampleTypeId] ?? '') : '';
    }

    /**
     * The next numbers a rule would issue, without taking them (live preview in Settings).
     *
     * @param  array<string, mixed>  $s  normalized settings
     * @return list<string>
     */
    public function preview(array $s, string $branchId, int $count = 3, ?string $sampleTypeId = null, ?CarbonInterface $at = null): array
    {
        $branch = $this->branch($branchId);
        $companyId = (string) $branch->company_id;
        $local = ($at ?? now())->copy()->setTimezone($this->timezone($companyId));
        [$type, $year] = SampleNumbering::counterKey($s['reset'], $local);
        $scope = str_contains($s['format'], '{BRANCH}') ? $branchId : null;
        $next = $this->sequences->peekCounter($type, $companyId, $scope, $year, (int) $s['start']);
        $prefix = $this->typePrefix($s, $sampleTypeId);

        return array_map(fn ($i) => SampleNumbering::render($s['format'], (string) $branch->code, $local, $next + $i, $prefix), range(0, $count - 1));
    }

    /** Make the next number of this rule equal $next (a lab that continues a paper register). */
    public function setNext(string $companyId, string $branchId, array $s, int $next): void
    {
        $branch = $this->branch($branchId, $companyId);
        $local = now()->setTimezone($this->timezone($companyId));
        [$type, $year] = SampleNumbering::counterKey($s['reset'], $local);
        $this->sequences->setCounter($type, $companyId, str_contains($s['format'], '{BRANCH}') ? $branch->id : null, $year, $next);
    }

    /**
     * A barcode typed or scanned at the desk: normalised (trimmed, upper case) and checked for characters, length and uniqueness in the company.
     *
     * @param  string|null  $exceptSampleId  the tube being renumbered (its own number is not a duplicate)
     */
    public function acceptManual(string $companyId, string $raw, ?string $exceptSampleId = null): string
    {
        $code = strtoupper(trim($raw));

        if (($problem = SampleNumbering::manualProblem($code)) !== null) {
            throw new LabRuleViolation($problem, 'barcode_invalid', 422);
        }

        $owner = DB::table('samples as s')->join('orders as o', fn ($j) => $j->on('o.id', '=', 's.order_id')->on('o.company_id', '=', 's.company_id'))
            ->where('s.company_id', $companyId)->where('s.barcode', $code)->when($exceptSampleId, fn ($q) => $q->where('s.id', '<>', $exceptSampleId))->value('o.order_no');

        if ($owner !== null) {
            throw new LabRuleViolation("The tube barcode {$code} is already used by order {$owner}.", 'barcode_duplicate', 422, ['barcode' => $code, 'order_no' => $owner]);
        }

        return $code;
    }

    private function branch(string $branchId, ?string $companyId = null): Branch
    {
        $companyId ??= app(CurrentTenant::class)->companyId();

        return Branch::withoutGlobalScopes()->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))->findOrFail($branchId);
    }
}
