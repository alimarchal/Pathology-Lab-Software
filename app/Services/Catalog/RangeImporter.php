<?php

namespace App\Services\Catalog;

use App\Models\Catalog\ReferenceRange;
use App\Models\Catalog\TestParameter;
use App\Models\User;
use App\Services\Admin\ReferenceRangeService;
use App\Services\AuditLogger;
use App\Support\Lab\RangeSource;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Imports a lab's OWN sourced reference ranges from CSV (one row = one parameter x sex x age band). Used by `lab:import-ranges` and the
 * "Import reference ranges" screen. Nothing is invented here: a row without a named source is refused, units are checked (and converted only
 * through the stored unit_conversions), bands may not overlap, and every row goes through the same ReferenceRangeService as the range editor.
 *
 * All rows are applied in ONE transaction and all-or-nothing: a single bad row means nothing is saved. A dry run runs the very same code and
 * rolls back, so the preview is exactly what the real import would do. Rows with no low, high or text are template rows the lab has not filled in:
 * they are skipped silently. A row for a band that holds only a text placeholder ("No validated paediatric reference range", "Assay specific")
 * replaces that placeholder in place (the id stays, so nothing that points at it breaks). Re-importing the same file changes nothing.
 */
class RangeImporter
{
    public const MAX_ROWS = 5000;

    public const MAX_PREVIEW_ROWS = 1000;

    private const SEX = ['a' => 'any', 'any' => 'any', 'all' => 'any', 'both' => 'any', 'm' => 'male', 'male' => 'male', 'f' => 'female', 'female' => 'female'];

    private const UNIT_DAYS = ['d' => 1, 'w' => 7, 'm' => 30, 'y' => 365];

    /** @var array<string, object|null> */
    private array $params = [];

    /** @var array<string, array<string, object>> analyte|from-unit|to-unit => conversion */
    private array $conversions = [];

    public function __construct(private readonly ReferenceRangeService $ranges, private readonly AuditLogger $audit) {}

    /**
     * Must run with the tenant already set (a request, or CurrentTenant::runAs). The caller checks the user's permission.
     *
     * @return array{ok: bool, dry_run: bool, file_errors: list<string>, summary: array<string, int>, rows: list<array<string, mixed>>, truncated: bool}
     */
    public function run(string $companyId, string $path, User $by, bool $dryRun = true, ?string $fileName = null): array
    {
        [$header, $lines, $fileErrors] = $this->read($path);
        $out = ['ok' => false, 'dry_run' => $dryRun, 'file_errors' => $fileErrors, 'summary' => ['rows' => 0, 'created' => 0, 'replaced' => 0, 'unchanged' => 0, 'skipped_blank' => 0, 'errors' => 0, 'warnings' => 0], 'rows' => [], 'truncated' => false];
        if ($fileErrors !== [] || $header === null) {
            return $out;
        }

        $this->params = $this->conversions = [];
        $this->loadParameters($companyId);
        $canVerify = $by->isPathologistApprover();
        $sources = [];

        DB::beginTransaction();
        try {
            foreach ($lines as [$line, $cols]) {
                $row = $this->row($header, $cols);
                $res = $this->one($companyId, $line, $row, $by, $canVerify);
                $out['summary']['rows']++;
                $out['summary'][$res['status'] === 'blank' ? 'skipped_blank' : ($res['status'] === 'error' ? 'errors' : $res['status'])]++;
                $out['summary']['warnings'] += count($res['warnings']);
                if (in_array($res['status'], ['created', 'replaced'], true)) {
                    $sources[$row['source_name']] = ($sources[$row['source_name']] ?? 0) + 1;
                }
                if ($res['status'] !== 'blank') {
                    if (count($out['rows']) < self::MAX_PREVIEW_ROWS || $res['status'] === 'error') {
                        $out['rows'][] = $res;
                    } else {
                        $out['truncated'] = true;
                    }
                }
            }

            $out['ok'] = $out['summary']['errors'] === 0;
            if (! $out['ok'] || $dryRun) {
                DB::rollBack();
            } else {
                if ($out['summary']['created'] + $out['summary']['replaced'] > 0) {
                    $this->audit->custom($companyId, null, 'custom', 'reference_range', $companyId, null, [
                        'action' => 'ranges_imported', 'by' => $by->id, 'file' => $fileName, 'created' => $out['summary']['created'], 'replaced' => $out['summary']['replaced'],
                        'unchanged' => $out['summary']['unchanged'], 'sources' => $sources,
                    ]);
                }
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $out;
    }

    // ---- one row ----------------------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, string>  $r
     * @return array<string, mixed>
     */
    private function one(string $companyId, int $line, array $r, User $by, bool $canVerify): array
    {
        $res = ['line' => $line, 'test_code' => $r['test_code'], 'parameter_code' => $r['parameter_code'], 'sex' => $r['sex'], 'band' => '', 'unit' => $r['unit'], 'low' => $r['low'], 'high' => $r['high'], 'status' => 'error', 'errors' => [], 'warnings' => []];

        if ($r['low'] === '' && $r['high'] === '' && $r['text_range'] === '' && $r['critical_low'] === '' && $r['critical_high'] === '') {
            return ['status' => 'blank'] + $res;
        }

        $e = [];
        $param = $this->params[mb_strtolower($r['test_code']).'|'.mb_strtolower($r['parameter_code'])] ?? null;
        if ($r['test_code'] === '' || $r['parameter_code'] === '') {
            $e[] = 'test_code and parameter_code are required.';
        } elseif ($param === null) {
            $e[] = "No active parameter {$r['parameter_code']} in test {$r['test_code']} in this catalog.";
        } elseif ($param->result_type === 'option' && ($r['low'] !== '' || $r['high'] !== '')) {
            $e[] = 'This parameter is not numeric: use text_range only.';
        }

        $sex = self::SEX[mb_strtolower($r['sex'] === '' ? 'a' : $r['sex'])] ?? null;
        $sex ?? $e[] = 'sex must be M, F or A (all).';

        [$min, $max, $ageError] = $this->ages($r);
        $ageError === null || $e[] = $ageError;

        $nums = [];
        foreach (['low', 'high', 'critical_low', 'critical_high'] as $k) {
            if ($r[$k] === '') {
                $nums[$k] = null;
            } elseif (preg_match('/^-?\d{1,12}(\.\d{1,8})?$/', $r[$k])) {
                $nums[$k] = (float) $r[$k];
            } else {
                $e[] = "{$k} must be a plain number (no < > or units): \"".mb_substr($r[$k], 0, 20).'".';
                $nums[$k] = null;
            }
        }

        $numeric = $r['low'] !== '' || $r['high'] !== '' || $r['critical_low'] !== '' || $r['critical_high'] !== '';
        if (mb_strlen($r['text_range']) > 255) {
            $e[] = 'text_range is longer than 255 characters.';
        }
        $sourceMissing = 'source_name is required (for example "In-house verified", "Tietz 7th ed. table X" or the manufacturer insert name).';
        if ($r['source_name'] === '') {
            $e !== [] && $e[] = $sourceMissing; // reported with the row's other problems; a row that changes nothing needs no source (see below)
        } elseif (mb_strlen($r['source_name']) > 300 || mb_strlen($r['source_note']) > 1500) {
            $e[] = 'source_name (300 characters) or source_note (1500 characters) is too long.';
        }
        if ($nums['low'] === null && $nums['high'] === null && $r['text_range'] === '' && $numeric) {
            $e[] = 'Enter a low or a high limit (critical limits alone are not a range).';
        }

        if ($param !== null && $numeric) {
            [$nums, $unitMsg, $converted] = $this->unit($companyId, $param, $r['unit'], $nums);
            $unitMsg === null || $e[] = $unitMsg;
            $converted === null || $res['warnings'][] = $converted;
        }

        [$verifiedBy, $verifiedDate, $vErr] = $this->verification($r);
        $vErr === null || $e[] = $vErr;
        $verify = $verifiedBy !== null && $vErr === null;
        if ($verify && ! $canVerify) {
            $verify = false;
            $res['warnings'][] = 'Not marked verified: only a user with results.approve can stamp a range verified. Imported as "needs review".';
        }

        if ($sex !== null && $min !== null) {
            $res['band'] = ucfirst($sex === 'any' ? 'all sexes' : $sex).', '.ReferenceRangeService::describeAge($min, $max);
        }

        if ($e !== []) {
            return ['errors' => $e] + $res;
        }

        /** @var object $param */
        $model = TestParameter::query()->find($param->id);
        if ($model === null) {
            return ['errors' => ['Parameter not found.']] + $res;
        }

        $existing = ReferenceRange::query()->where('parameter_id', $param->id)->where('sex', $sex)->where('age_min_days', $min)
            ->when($max === null, fn ($q) => $q->whereNull('age_max_days'), fn ($q) => $q->where('age_max_days', $max))
            ->whereNull('effective_to')->first();

        $textOnly = $existing !== null && $existing->low === null && $existing->high === null;
        if ($existing !== null && ! $textOnly) {
            if ($this->same($existing, $nums, $r['text_range'])) {
                return ['status' => 'unchanged'] + $res;
            }

            return ['errors' => ['This band already has a numeric range ('.$this->show($existing).'). Edit it in the catalog editor, or delete it first, then import again.']] + $res;
        }
        if ($existing !== null && $nums['low'] === null && $nums['high'] === null && (string) $existing->text_range === $r['text_range']) {
            return ['status' => 'unchanged'] + $res;
        }

        if ($r['source_name'] === '') {
            return ['errors' => [$sourceMissing]] + $res;
        }

        $data = [
            'sex' => $sex, 'age_min_days' => $min, 'age_max_days' => $max, 'low' => $nums['low'], 'high' => $nums['high'],
            'critical_low' => $nums['critical_low'], 'critical_high' => $nums['critical_high'], 'text_range' => $r['text_range'] === '' ? null : $r['text_range'],
            'citation' => RangeSource::citation($r['source_name'], $r['source_note'], $verify ? $verifiedBy : null, $verify ? $verifiedDate : null),
            'source_type' => $r['source_type'] !== '' && in_array($r['source_type'], RangeSource::ASSIGNABLE, true) ? $r['source_type'] : RangeSource::infer($r['source_name']),
            'source_year' => RangeSource::year($r['source_name']), 'verified_from_primary_source' => $verify,
        ];

        try {
            $saved = $this->ranges->save($model, $data, $by, $existing, $verify);
            if ($verify && ! $saved->fresh()->verified_from_primary_source) {
                // a verified placeholder that changed numbers is reset by the database trigger in the same UPDATE; the lab's fresh declaration covers the new numbers
                $saved->forceFill(['verified_from_primary_source' => true, 'condition' => null, 'reviewed_by' => $by->id, 'reviewed_at' => now()])->save();
            }
        } catch (ValidationException $v) {
            return ['errors' => array_values(array_unique(array_merge(...array_values($v->errors()))))] + $res;
        } catch (QueryException $q) {
            return ['errors' => ['The database refused this range (overlapping band or dates). Check the age window.']] + $res;
        }

        return ['status' => $existing === null ? 'created' : 'replaced', 'verified' => $verify] + $res;
    }

    // ---- parsing ----------------------------------------------------------------------------------------------------------------------

    /** @return array{0: ?array<string, int>, 1: list<array{0: int, 1: list<string|null>}>, 2: list<string>} */
    private function read(string $path): array
    {
        $h = @fopen($path, 'r');
        if ($h === false) {
            return [null, [], ['Cannot read the file.']];
        }

        $first = fgetcsv($h);
        if ($first === false || $first === [null]) {
            fclose($h);

            return [null, [], ['The file is empty.']];
        }

        $names = array_map(fn ($c) => mb_strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))), $first);
        $header = [];
        foreach ($names as $i => $n) {
            $header[$n] ??= $i;
        }
        $missing = array_values(array_filter(['test_code', 'parameter_code', 'source_name'], fn ($k) => ! isset($header[$k])));
        if (! isset($header['low']) && ! isset($header['high']) && ! isset($header['text_range'])) {
            $missing[] = 'low / high / text_range';
        }
        if ($missing !== []) {
            fclose($h);

            return [null, [], ['The first row must be a header. Missing column(s): '.implode(', ', $missing).'. Download the template from this screen.']];
        }

        $lines = [];
        $n = 1;
        $errors = [];
        while (($cols = fgetcsv($h)) !== false) {
            $n++;
            if ($cols === [null]) {
                continue;
            }
            if (count($lines) >= self::MAX_ROWS) {
                $errors[] = 'More than '.self::MAX_ROWS.' rows: split the file.';
                break;
            }
            $lines[] = [$n, $cols];
        }
        fclose($h);

        return [$header, $lines, $errors];
    }

    /**
     * @param  array<string, int>  $header
     * @param  list<string|null>  $cols
     * @return array<string, string>
     */
    private function row(array $header, array $cols): array
    {
        $get = fn (string $k) => isset($header[$k]) ? trim((string) ($cols[$header[$k]] ?? '')) : '';
        $out = [];
        foreach (['test_code', 'parameter_code', 'sex', 'age_from', 'age_to', 'age_unit', 'low', 'high', 'unit', 'text_range', 'critical_low', 'critical_high', 'source_name', 'source_note', 'verified_by', 'verified_date', 'source_type'] as $k) {
            $out[$k] = $get($k);
        }

        // a spreadsheet may write 7,5 for 7.5 only in some locales: refuse rather than guess (caught by the number check)
        return $out;
    }

    /** @return array{0: ?int, 1: ?int, 2: ?string} age_min_days, age_max_days (null = no upper limit), error */
    private function ages(array $r): array
    {
        $unit = mb_strtolower($r['age_unit']);
        if (($r['age_from'] !== '' || $r['age_to'] !== '') && ! isset(self::UNIT_DAYS[$unit])) {
            return [null, null, 'age_unit must be d (days), w (weeks), m (months of 30 days) or y (years of 365 days).'];
        }

        $days = function (string $v) use ($unit): int|string {
            if (! preg_match('/^\d{1,5}(\.\d{1,2})?$/', $v)) {
                return "age \"{$v}\" must be a non-negative number.";
            }
            $d = (float) $v * self::UNIT_DAYS[$unit];

            return abs($d - round($d)) > 1e-6 ? "age {$v} {$unit} is not a whole number of days." : (int) round($d);
        };

        $min = $r['age_from'] === '' ? 0 : $days($r['age_from']);
        $max = $r['age_to'] === '' ? null : $days($r['age_to']);
        foreach ([$min, $max] as $v) {
            if (is_string($v)) {
                return [null, null, $v];
            }
        }
        if ($min > 60000 || ($max !== null && $max > 60000)) {
            return [null, null, 'Ages above 60000 days (about 164 years) are not accepted.'];
        }
        if ($max !== null && $max <= $min) {
            return [$min, $max, 'age_to must be greater than age_from (the band is from age_from up to, not including, age_to).'];
        }

        return [$min, $max, null];
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} verified_by, verified_date (Y-m-d), error */
    private function verification(array $r): array
    {
        if ($r['verified_by'] === '' && $r['verified_date'] === '') {
            return [null, null, null];
        }
        if ($r['verified_by'] === '' || $r['verified_date'] === '') {
            return [null, null, 'verified_by and verified_date go together: fill both, or neither.'];
        }
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $r['verified_date']);
        } catch (\Throwable) {
            $date = false;
        }
        if ($date === false || $date->format('Y-m-d') !== $r['verified_date'] || $date->year < 1990) {
            return [null, null, 'verified_date must be a real date written YYYY-MM-DD.'];
        }
        if ($date->isFuture()) {
            return [null, null, 'verified_date cannot be in the future.'];
        }
        if (mb_strlen($r['verified_by']) > 120) {
            return [null, null, 'verified_by is too long.'];
        }

        return [$r['verified_by'], $r['verified_date'], null];
    }

    // ---- units ------------------------------------------------------------------------------------------------------------------------

    /**
     * The row's unit must be the parameter's unit, or one the stored unit_conversions can convert (SI <-> conventional of that analyte).
     * Conversions are applied to all four limits; the converted values are stated in the row's warnings.
     *
     * @param  array<string, float|null>  $nums
     * @return array{0: array<string, float|null>, 1: ?string, 2: ?string} numbers in the parameter's unit, error, conversion note
     */
    private function unit(string $companyId, object $param, string $given, array $nums): array
    {
        $own = $param->unit;
        if ($own === null || $own === '') {
            return [$nums, $given === '' ? null : "This parameter has no unit; leave the unit column empty (got \"{$given}\").", null];
        }
        if ($given === '') {
            return [$nums, "unit is required (this parameter is measured in {$own}).", null];
        }
        if ($this->norm($given) === $this->norm($own)) {
            return [$nums, null, null];
        }

        $conv = $this->conversion($companyId, (string) $param->parameter_code, $own, $given);
        if ($conv === null) {
            return [$nums, "Unit \"{$given}\" does not match the parameter unit \"{$own}\" and no stored conversion exists for {$param->parameter_code}. Convert the limits yourself or fix the unit.", null];
        }

        $out = [];
        foreach ($nums as $k => $v) {
            $out[$k] = $v === null ? null : round($conv['fn']($v), 6);
        }
        $fmt = fn (?float $v) => $v === null ? '-' : rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');

        return [$out, null, "Converted from {$given} to {$own}: ".$fmt($out['low']).' to '.$fmt($out['high']).'.'];
    }

    /** @return ?array{fn: \Closure} */
    private function conversion(string $companyId, string $analyte, string $ownUnit, string $givenUnit): ?array
    {
        $this->conversions[$companyId] ??= collect(DB::select(
            'SELECT uc.analyte_code, uc.factor, uc.offset_value, cu.code AS conv_unit, su.code AS si_unit
             FROM unit_conversions uc
             JOIN units cu ON cu.company_id = uc.company_id AND cu.id = uc.conventional_unit_id
             JOIN units su ON su.company_id = uc.company_id AND su.id = uc.si_unit_id
             WHERE uc.company_id = ? AND uc.deleted_at IS NULL', [$companyId]))->groupBy(fn ($r) => mb_strtolower($r->analyte_code))->all();

        foreach ($this->conversions[$companyId][mb_strtolower($analyte)] ?? [] as $c) {
            $factor = (float) $c->factor;
            $offset = (float) $c->offset_value;
            if ($this->norm($c->conv_unit) === $this->norm($ownUnit) && $this->norm($c->si_unit) === $this->norm($givenUnit)) {
                return ['fn' => fn (float $v) => ($v - $offset) / $factor]; // SI typed, conventional stored
            }
            if ($this->norm($c->si_unit) === $this->norm($ownUnit) && $this->norm($c->conv_unit) === $this->norm($givenUnit)) {
                return ['fn' => fn (float $v) => $v * $factor + $offset]; // conventional typed, SI stored
            }
        }

        return null;
    }

    private function norm(string $unit): string
    {
        return str_replace(['µ', 'μ', '×', '·', '³', ' '], ['u', 'u', 'x', '', '^3', ''], mb_strtolower(trim($unit)));
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------------------------

    private function loadParameters(string $companyId): void
    {
        $rows = DB::table('test_parameters as tp')->join('tests as t', 't.id', '=', 'tp.test_id')->leftJoin('units as u', 'u.id', '=', 'tp.unit_id')
            ->where('tp.company_id', $companyId)->whereNull('tp.deleted_at')->whereNull('t.deleted_at')->where('tp.kind', 'parameter')
            ->get(['tp.id', 'tp.code as parameter_code', 't.code as test_code', 'tp.result_type', 'u.code as unit']);

        foreach ($rows as $p) {
            $this->params[mb_strtolower($p->test_code).'|'.mb_strtolower($p->parameter_code)] = $p;
        }
    }

    /** @param array<string, float|null> $nums */
    private function same(ReferenceRange $r, array $nums, string $text): bool
    {
        foreach (['low', 'high', 'critical_low', 'critical_high'] as $k) {
            $a = $r->getRawOriginal($k);
            if (($a === null) !== ($nums[$k] === null) || ($a !== null && abs((float) $a - $nums[$k]) > 1e-6)) {
                return false;
            }
        }

        return $text === '' || $text === (string) $r->text_range;
    }

    private function show(ReferenceRange $r): string
    {
        $f = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');

        return trim($f($r->low).' - '.$f($r->high), ' -') ?: (string) $r->text_range;
    }
}
