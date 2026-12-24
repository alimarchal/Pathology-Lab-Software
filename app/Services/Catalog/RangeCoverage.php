<?php

namespace App\Services\Catalog;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What is still missing in a company's reference ranges, and the fill-in template / review export built from the same rules.
 *
 *  - "Range needed" (parameter): an active numeric or calculated parameter of an active test that has NO live range with a low or high limit.
 *  - "Open band" (template row): a live range that holds only text (the "No validated paediatric reference range" and "Assay specific"
 *    placeholders), or a "range needed" parameter that has no range row at all (one open row for all ages and sexes).
 *
 * Everything is scoped to the company id passed in (the caller takes it from the tenant); nothing is cached, so a saved range shows at once.
 */
class RangeCoverage
{
    /** SQL for the "parameters of this test that still need a numeric range" count, correlated on tests.id (used by the catalog list and filter) */
    public const TEST_NEEDED_SQL = "(select count(*) from test_parameters np where np.test_id = tests.id and np.deleted_at is null and np.kind = 'parameter' and np.is_active and np.result_type in ('numeric','formula') and not exists (select 1 from reference_ranges nr where nr.parameter_id = np.id and nr.deleted_at is null and (nr.low is not null or nr.high is not null)))";

    /** @return array{parameters: int, with_range: int, needed: int, open_bands: int, text_bands: int, percent: float} */
    public function summary(string $companyId): array
    {
        $r = DB::selectOne(<<<'SQL'
            WITH p AS (
                SELECT tp.id FROM test_parameters tp JOIN tests t ON t.id = tp.test_id
                WHERE tp.company_id = ? AND tp.deleted_at IS NULL AND tp.kind = 'parameter' AND tp.is_active AND tp.result_type IN ('numeric','formula')
                  AND t.deleted_at IS NULL AND t.is_active
            ), r AS (
                SELECT rr.parameter_id,
                       count(*) FILTER (WHERE rr.low IS NOT NULL OR rr.high IS NOT NULL) AS num,
                       count(*) FILTER (WHERE rr.low IS NULL AND rr.high IS NULL) AS txt
                FROM reference_ranges rr WHERE rr.company_id = ? AND rr.deleted_at IS NULL GROUP BY rr.parameter_id
            )
            SELECT count(*) AS parameters,
                   count(*) FILTER (WHERE coalesce(r.num, 0) > 0) AS with_range,
                   count(*) FILTER (WHERE coalesce(r.num, 0) = 0) AS needed,
                   count(*) FILTER (WHERE r.parameter_id IS NULL) AS without_rows,
                   coalesce(sum(r.txt), 0) AS text_bands
            FROM p LEFT JOIN r ON r.parameter_id = p.id
        SQL, [$companyId, $companyId]);

        $total = (int) $r->parameters;
        $with = (int) $r->with_range;

        return [
            'parameters' => $total, 'with_range' => $with, 'needed' => (int) $r->needed,
            'open_bands' => (int) $r->text_bands + (int) $r->without_rows, 'text_bands' => (int) $r->text_bands,
            'percent' => $total === 0 ? 100.0 : round($with * 100 / $total, 1),
        ];
    }

    /**
     * The fill-in template: one row per open band, department then test then parameter order. Empty low / high / source columns for the lab to fill.
     *
     * @return \Generator<int, list<string>>
     */
    public function template(string $companyId): \Generator
    {
        yield self::TEMPLATE_HEADER;

        $q = $this->base($companyId)->whereRaw('(rr.id IS NULL OR (rr.low IS NULL AND rr.high IS NULL))');

        foreach ($q->cursor() as $r) {
            $hasBand = $r->range_id !== null;
            [$from, $to, $unit] = $hasBand ? $this->window((int) $r->age_min_days, $r->age_max_days === null ? null : (int) $r->age_max_days) : ['0', '', 'y'];

            yield [
                $this->safe($r->department), $this->safe($r->test_code), $this->safe($r->test_name), $this->safe($r->parameter_code), $this->safe($r->parameter_name), (string) $r->unit,
                $hasBand ? strtoupper(['any' => 'A', 'male' => 'M', 'female' => 'F'][$r->sex]) : 'A', $from, $to, $unit,
                '', '', '', '', '', '', '', '', '', $hasBand ? $this->safe((string) $r->text_range) : '(no range yet)',
            ];
        }
    }

    /**
     * Every live range of the company, for review by a pathologist. Same columns as the template, so the file can be corrected and imported again.
     *
     * @return \Generator<int, list<string>>
     */
    public function export(string $companyId): \Generator
    {
        yield [...self::TEMPLATE_HEADER, 'source_type', 'verified_from_primary_source', 'needs_review'];

        foreach ($this->base($companyId)->whereNotNull('rr.id')->addSelect('rr.low', 'rr.high', 'rr.critical_low', 'rr.critical_high', 'rr.source_type', 'rr.citation', 'rr.verified_from_primary_source', 'rr.condition')->cursor() as $r) {
            [$from, $to, $unit] = $this->window((int) $r->age_min_days, $r->age_max_days === null ? null : (int) $r->age_max_days);
            $n = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');

            yield [
                $this->safe($r->department), $this->safe($r->test_code), $this->safe($r->test_name), $this->safe($r->parameter_code), $this->safe($r->parameter_name), (string) $r->unit,
                strtoupper(['any' => 'A', 'male' => 'M', 'female' => 'F'][$r->sex]), $from, $to, $unit,
                $n($r->low), $n($r->high), $this->safe((string) $r->text_range), $n($r->critical_low), $n($r->critical_high),
                $this->safe((string) $r->citation), '', '', '', '', $r->source_type, $r->verified_from_primary_source ? 'yes' : 'no', $r->condition === 'needs_review' ? 'yes' : 'no',
            ];
        }
    }

    public const TEMPLATE_HEADER = [
        'department', 'test_code', 'test_name', 'parameter_code', 'name', 'unit', 'sex', 'age_from', 'age_to', 'age_unit',
        'low', 'high', 'text_range', 'critical_low', 'critical_high', 'source_name', 'source_note', 'verified_by', 'verified_date', 'current_range',
    ];

    /** @return Builder */
    private function base(string $companyId)
    {
        return DB::table('test_parameters as tp')
            ->join('tests as t', 't.id', '=', 'tp.test_id')->leftJoin('departments as d', 'd.id', '=', 't.department_id')->leftJoin('units as u', 'u.id', '=', 'tp.unit_id')
            ->leftJoin('reference_ranges as rr', fn ($j) => $j->on('rr.parameter_id', '=', 'tp.id')->whereNull('rr.deleted_at'))
            ->where('tp.company_id', $companyId)->whereNull('tp.deleted_at')->where('tp.kind', 'parameter')->where('tp.is_active', true)
            ->whereIn('tp.result_type', ['numeric', 'formula'])->whereNull('t.deleted_at')->where('t.is_active', true)
            ->orderByRaw('lower(d.name) collate "C" nulls last')->orderByRaw('lower(t.name) collate "C"')->orderBy('t.code')->orderBy('tp.sort_order')->orderBy('tp.name')
            ->orderByRaw("case rr.sex when 'any' then 0 when 'male' then 1 else 2 end")->orderBy('rr.age_min_days')
            ->select('d.name as department', 't.code as test_code', 't.name as test_name', 'tp.code as parameter_code', 'tp.name as parameter_name', 'u.code as unit',
                'rr.id as range_id', 'rr.sex', 'rr.age_min_days', 'rr.age_max_days', 'rr.text_range');
    }

    /** @return array{0: string, 1: string, 2: string} age_from, age_to ('' = no upper limit), unit: years if both ends are whole years, else months, else days */
    private function window(int $min, ?int $max): array
    {
        foreach ([['y', 365], ['m', 30]] as [$u, $d]) {
            if ($min % $d === 0 && ($max === null || $max % $d === 0)) {
                return [(string) intdiv($min, $d), $max === null ? '' : (string) intdiv($max, $d), $u];
            }
        }

        return [(string) $min, $max === null ? '' : (string) $max, 'd'];
    }

    /** Spreadsheet formula injection: a text cell must never start as a formula when the file is opened in Excel. */
    private function safe(?string $v): string
    {
        $v = (string) $v;

        return $v !== '' && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
    }
}
