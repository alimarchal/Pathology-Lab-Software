<?php

namespace App\Services\Catalog;

use App\Exceptions\LabRuleViolation;
use App\Models\Catalog\ClinicalSignoff;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Lab\LabAudit;
use App\Support\Lab\LabSettings;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Clinical sign-off, enforced in code.
 *
 * Review status lives where it always lived: `reference_ranges.condition = 'needs_review'` (NULL = reviewed; critical limits are columns of the
 * same row, so they share the status) and `narrative_templates.review_status`. A pathologist (results.approve) signs a department or everything
 * off here; the database puts a row back to needs_review the moment its clinical content changes (reference_ranges_reset_verified), so a later
 * edit invalidates the sign-off for the changed rows only. Each sign-off is an append-only `clinical_signoffs` row with a hash of the scope.
 *
 * While a range USED by a result is unreviewed: the sheet marks the row, the printed report carries a footer line, and, when the company
 * setting `results.block_unreviewed_ranges` is on, approval / report issue is refused with a 422 naming the parameter.
 */
class ClinicalSignoffService
{
    public const BLOCK_SETTING = 'results.block_unreviewed_ranges';

    public const FOOTER_EN = 'Some reference ranges in this report have not been clinically reviewed by the laboratory';

    public const FOOTER_UR = 'اس رپورٹ کی کچھ حوالہ حدود کا لیبارٹری کی جانب سے طبی جائزہ نہیں لیا گیا';

    public function __construct(private readonly LabAudit $audit, private readonly CurrentTenant $tenant) {}

    public static function blockEnabled(): bool
    {
        return (bool) LabSettings::get(self::BLOCK_SETTING, false);
    }

    public function setBlock(User $by, bool $on): void
    {
        $company = (string) $this->tenant->companyId();
        $was = self::blockEnabled();
        $row = Setting::put('results', self::BLOCK_SETTING, $on);
        if ($was !== $on) {
            $this->audit->custom($company, null, $on ? 'range_block_enabled' : 'range_block_disabled', 'setting', (string) $row->id, ['enabled' => $was], ['enabled' => $on, 'by' => $by->getKey()]);
        }
    }

    // ------------------------------------------------------------------ overview

    /**
     * @return array{departments: list<array<string, mixed>>, totals: array<string, int>, last: ?array<string, mixed>, history: list<array<string, mixed>>, catalog_hash: string, matches_last_signoff: ?bool, block_unreviewed_ranges: bool}
     */
    public function overview(string $companyId): array
    {
        $ranges = collect(DB::select(
            "SELECT t.department_id, count(*) AS total, count(*) FILTER (WHERE rr.condition = 'needs_review') AS unreviewed,
                    count(*) FILTER (WHERE rr.condition = 'needs_review' AND (rr.critical_low IS NOT NULL OR rr.critical_high IS NOT NULL)) AS unreviewed_critical
             FROM reference_ranges rr
             JOIN test_parameters tp ON tp.company_id = rr.company_id AND tp.id = rr.parameter_id
             JOIN tests t ON t.company_id = tp.company_id AND t.id = tp.test_id
             WHERE rr.company_id = ? AND rr.deleted_at IS NULL AND tp.deleted_at IS NULL AND t.deleted_at IS NULL
             GROUP BY t.department_id",
            [$companyId],
        ))->keyBy('department_id');

        $templates = collect(DB::select(
            "SELECT department_id, count(*) AS total, count(*) FILTER (WHERE review_status = 'needs_review') AS unreviewed
             FROM narrative_templates WHERE company_id = ? AND deleted_at IS NULL GROUP BY department_id",
            [$companyId],
        ))->keyBy(fn ($r) => $r->department_id ?? '');

        $rows = [];
        foreach (DB::table('departments')->where('company_id', $companyId)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name']) as $d) {
            $rows[] = $this->row($d->id, $d->name, $d->code, $ranges->get($d->id), $templates->get($d->id));
        }
        if ($templates->has('') && (int) $templates->get('')->unreviewed > 0) {
            $rows[] = $this->row(null, 'No department', null, null, $templates->get(''));
        }

        $totals = [
            'ranges_total' => array_sum(array_column($rows, 'ranges_total')), 'ranges_unreviewed' => array_sum(array_column($rows, 'ranges_unreviewed')),
            'critical_unreviewed' => array_sum(array_column($rows, 'critical_unreviewed')),
            'templates_total' => array_sum(array_column($rows, 'templates_total')), 'templates_unreviewed' => array_sum(array_column($rows, 'templates_unreviewed')),
        ];

        $history = DB::table('clinical_signoffs as s')->join('users as u', fn ($j) => $j->on('u.company_id', '=', 's.company_id')->on('u.id', '=', 's.signed_by'))
            ->leftJoin('departments as d', fn ($j) => $j->on('d.company_id', '=', 's.company_id')->on('d.id', '=', 's.department_id'))
            ->where('s.company_id', $companyId)->orderByDesc('s.signed_at')->limit(15)
            ->get(['s.id', 's.scope', 's.department_id', 'd.name as department', 'u.name as signed_by', 's.signed_at', 's.catalog_hash', 's.ranges_signed', 's.templates_signed', 's.note'])
            ->map(fn ($r) => (array) $r)->all();

        $last = $history[0] ?? null;
        $hash = $this->catalogHash($companyId);
        $lastAll = collect($history)->firstWhere('scope', 'all');

        return [
            'departments' => $rows, 'totals' => $totals, 'last' => $last, 'history' => $history, 'catalog_hash' => $hash,
            // the whole-catalog hash recorded by the newest "everything" sign-off against the catalog as it is now (false = something changed since)
            'matches_last_signoff' => $lastAll === null ? null : hash_equals((string) $lastAll['catalog_hash'], $hash),
            'block_unreviewed_ranges' => self::blockEnabled(),
        ];
    }

    /** Small payload for the owner's dashboard hint. @return array{unreviewed_ranges: int, unreviewed_templates: int, last_signed_at: ?string, last_signed_by: ?string, blocking: bool} */
    public function hint(string $companyId): array
    {
        $r = DB::selectOne(
            "SELECT (SELECT count(*) FROM reference_ranges rr JOIN test_parameters tp ON tp.company_id = rr.company_id AND tp.id = rr.parameter_id JOIN tests t ON t.company_id = tp.company_id AND t.id = tp.test_id
                     WHERE rr.company_id = ? AND rr.condition = 'needs_review' AND rr.deleted_at IS NULL AND tp.deleted_at IS NULL AND t.deleted_at IS NULL) AS ranges,
                    (SELECT count(*) FROM narrative_templates WHERE company_id = ? AND review_status = 'needs_review' AND deleted_at IS NULL) AS templates",
            [$companyId, $companyId],
        );
        $last = DB::table('clinical_signoffs as s')->join('users as u', fn ($j) => $j->on('u.company_id', '=', 's.company_id')->on('u.id', '=', 's.signed_by'))
            ->where('s.company_id', $companyId)->orderByDesc('s.signed_at')->first(['s.signed_at', 'u.name']);

        return [
            'unreviewed_ranges' => (int) $r->ranges, 'unreviewed_templates' => (int) $r->templates,
            'last_signed_at' => $last === null ? null : (string) $last->signed_at, 'last_signed_by' => $last?->name, 'blocking' => self::blockEnabled(),
        ];
    }

    /** @return array<string, mixed> */
    private function row(?string $id, string $name, ?string $code, ?object $ranges, ?object $templates): array
    {
        return [
            'department_id' => $id, 'name' => $name, 'code' => $code,
            'ranges_total' => (int) ($ranges->total ?? 0), 'ranges_unreviewed' => (int) ($ranges->unreviewed ?? 0), 'critical_unreviewed' => (int) ($ranges->unreviewed_critical ?? 0),
            'templates_total' => (int) ($templates->total ?? 0), 'templates_unreviewed' => (int) ($templates->unreviewed ?? 0),
        ];
    }

    // ------------------------------------------------------------------ sign-off

    /**
     * Mark what is still needs_review in the scope as reviewed. $departmentId null with $scope 'all' = the whole catalog; 'unassigned' = templates without a department.
     *
     * @param  'all'|'department'|'unassigned'  $scope
     */
    public function signOff(User $by, string $scope, ?string $departmentId, ?string $note = null): ClinicalSignoff
    {
        if (! $by->isPathologistApprover() || ! $by->can('catalog.clinical_signoff')) {
            throw new LabRuleViolation('Only a pathologist can sign off reference ranges and templates.', 'forbidden', 403);
        }
        $company = (string) $this->tenant->companyId();
        if ($scope === 'department' && ($departmentId === null || ! DB::table('departments')->where('company_id', $company)->where('id', $departmentId)->exists())) {
            throw new LabRuleViolation('Choose a department of this laboratory.', 'unknown_department');
        }

        return DB::transaction(function () use ($by, $scope, $departmentId, $note, $company) {
            $dept = $scope === 'department' ? $departmentId : null;

            $ranges = $scope === 'unassigned' ? 0 : DB::update(
                "UPDATE reference_ranges rr SET condition = NULL, reviewed_by = ?, reviewed_at = now(), updated_at = now()
                 FROM test_parameters tp, tests t
                 WHERE rr.company_id = ? AND rr.condition = 'needs_review' AND rr.deleted_at IS NULL
                   AND tp.company_id = rr.company_id AND tp.id = rr.parameter_id AND tp.deleted_at IS NULL
                   AND t.company_id = tp.company_id AND t.id = tp.test_id AND t.deleted_at IS NULL".($dept === null ? '' : ' AND t.department_id = ?'),
                [$by->getKey(), $company, ...($dept === null ? [] : [$dept])],
            );

            $templates = DB::update(
                "UPDATE narrative_templates SET review_status = 'reviewed', reviewed_by = ?, reviewed_at = now(), updated_at = now()
                 WHERE company_id = ? AND review_status = 'needs_review' AND deleted_at IS NULL".($scope === 'department' ? ' AND department_id = ?' : ($scope === 'unassigned' ? ' AND department_id IS NULL' : '')),
                [$by->getKey(), $company, ...($scope === 'department' ? [$dept] : [])],
            );

            $signoff = ClinicalSignoff::query()->create([
                'scope' => $scope, 'department_id' => $dept, 'signed_by' => $by->getKey(), 'signed_at' => now(), 'catalog_hash' => $this->catalogHash($company, $scope === 'department' ? $dept : null, $scope === 'unassigned'),
                'ranges_signed' => $ranges, 'templates_signed' => $templates, 'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 500),
            ]);
            $this->audit->custom($company, null, 'clinical_signoff', 'clinical_signoff', (string) $signoff->getKey(), null, [
                'scope' => $scope, 'department_id' => $dept, 'ranges' => $ranges, 'templates' => $templates, 'hash' => $signoff->catalog_hash, 'by' => $by->getKey(),
            ]);

            return $signoff;
        });
    }

    /**
     * Fingerprint of everything a sign-off covers: the clinical columns of every live range (including critical limits and context) and the wording of every
     * template, in a fixed order. Equal hash = nothing changed. Computed in the database so the text is never pulled into PHP.
     */
    public function catalogHash(string $companyId, ?string $departmentId = null, bool $unassigned = false): string
    {
        $dept = $departmentId === null ? '' : ' AND t.department_id = ?';
        $ranges = $unassigned ? '' : (string) DB::scalar(
            "SELECT md5(COALESCE(string_agg(format('%s|%s|%s|%s|%s|%s|%s|%s|%s|%s|%s|%s|%s', rr.id, rr.sex, rr.context, rr.age_min_days, rr.age_max_days, rr.low, rr.high, rr.critical_low, rr.critical_high, rr.text_range, rr.method_id, rr.effective_from, rr.effective_to), E'\\n' ORDER BY rr.id), ''))
             FROM reference_ranges rr
             JOIN test_parameters tp ON tp.company_id = rr.company_id AND tp.id = rr.parameter_id
             JOIN tests t ON t.company_id = tp.company_id AND t.id = tp.test_id
             WHERE rr.company_id = ? AND rr.deleted_at IS NULL AND tp.deleted_at IS NULL AND t.deleted_at IS NULL".$dept,
            [$companyId, ...($departmentId === null ? [] : [$departmentId])],
        );

        $tplWhere = $unassigned ? ' AND nt.department_id IS NULL' : ($departmentId === null ? '' : ' AND nt.department_id = ?');
        $templates = (string) DB::scalar(
            "SELECT md5(COALESCE(string_agg(format('%s|%s|%s|%s|%s|%s|%s|%s', nt.id, nt.name, nt.modality, nt.language, nt.description, nt.impression_default, nt.recommendation_default,
                    (SELECT md5(COALESCE(string_agg(format('%s|%s|%s|%s|%s|%s', s.key, s.title, s.default_text, s.field_type, s.unit, s.options), E'\\n' ORDER BY s.key), '')) FROM narrative_template_sections s WHERE s.company_id = nt.company_id AND s.template_id = nt.id)),
                    E'\\n' ORDER BY nt.id), ''))
             FROM narrative_templates nt WHERE nt.company_id = ? AND nt.deleted_at IS NULL".$tplWhere,
            [$companyId, ...($unassigned || $departmentId === null ? [] : [$departmentId])],
        );

        return md5($ranges.'#'.$templates);
    }

    // ------------------------------------------------------------------ enforcement

    /**
     * Parameters whose result uses an unreviewed range, for the given results (empty when none). Skips the query when there is nothing to check.
     *
     * @param  list<string>  $resultIds
     * @return list<array{result_id: string, parameter: string, code: string, test: string}>
     */
    public function unreviewedForResults(string $companyId, array $resultIds): array
    {
        if ($resultIds === []) {
            return [];
        }

        return $this->unreviewedQuery($companyId)->whereIn('r.id', $resultIds)->get()->map(fn ($r) => (array) $r)->all();
    }

    /**
     * Same for the approved results of some order lines (the report being issued).
     *
     * @param  list<string>  $itemIds
     * @return list<array{result_id: string, parameter: string, code: string, test: string}>
     */
    public function unreviewedForItems(string $companyId, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return $this->unreviewedQuery($companyId)->whereIn('r.order_item_id', $itemIds)->whereIn('r.status', ['approved', 'amended'])->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return Builder */
    private function unreviewedQuery(string $companyId)
    {
        return DB::table('results as r')
            ->join('reference_ranges as rr', fn ($j) => $j->on('rr.company_id', '=', 'r.company_id')->on('rr.id', '=', 'r.reference_range_id'))
            ->join('test_parameters as tp', fn ($j) => $j->on('tp.company_id', '=', 'r.company_id')->on('tp.id', '=', 'r.parameter_id'))
            ->join('order_items as oi', fn ($j) => $j->on('oi.company_id', '=', 'r.company_id')->on('oi.id', '=', 'r.order_item_id'))
            ->join('tests as t', fn ($j) => $j->on('t.company_id', '=', 'oi.company_id')->on('t.id', '=', 'oi.test_id'))
            ->where('r.company_id', $companyId)->where('rr.condition', 'needs_review')
            ->orderBy('t.name')->orderBy('tp.name')
            ->select(['r.id as result_id', 'tp.name as parameter', 'tp.code', 't.name as test']);
    }

    /** Does this report / result set print the "ranges not reviewed" footer? Always checked against the CURRENT review state. @param  list<string>  $rangeIds */
    public function anyUnreviewed(string $companyId, array $rangeIds): bool
    {
        $rangeIds = array_values(array_unique(array_filter($rangeIds)));

        return $rangeIds !== [] && DB::table('reference_ranges')->where('company_id', $companyId)->whereIn('id', $rangeIds)->where('condition', 'needs_review')->exists();
    }

    /**
     * Refuse (422, naming the parameters) when the company blocks approval while ranges are unreviewed and one of these rows uses such a range.
     *
     * @param  list<array{result_id: string, parameter: string, code: string, test: string}>  $hits
     */
    public static function refuse(array $hits, string $what): never
    {
        $names = array_values(array_unique(array_map(fn ($h) => $h['parameter'].' ('.$h['test'].')', $hits)));
        $shown = implode(', ', array_slice($names, 0, 5)).(count($names) > 5 ? ' and '.(count($names) - 5).' more' : '');

        throw new LabRuleViolation(
            "Cannot {$what}: the reference range for {$shown} has not been clinically reviewed. A pathologist must sign it off in Settings > Clinical sign-off.",
            'range_unreviewed', 422, ['parameters' => array_map(fn ($h) => ['result_id' => $h['result_id'], 'parameter' => $h['parameter'], 'code' => $h['code'], 'test' => $h['test']], $hits)],
        );
    }
}
