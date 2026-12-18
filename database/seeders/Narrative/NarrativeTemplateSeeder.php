<?php

namespace Database\Seeders\Narrative;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds ready-to-fill narrative report templates (ultrasound, Doppler, X-ray, ECG, echo, histopathology, cytology, PBF, bone marrow,
 * culture & sensitivity, molecular ...) for one company, creates the Radiology & Imaging catalog tests the catalog lacked, and links every
 * free-text catalog test to its template. Called from TestCatalogSeeder::seedCompany (so `migrate:fresh --seed` and `lab:seed-catalog` both run it).
 *
 * Create-if-missing (by template code / test code): existing rows are never overwritten, a template the lab soft-deleted is not resurrected,
 * a template with the same code that the lab created itself (no seed_hash) is left alone and its tests are not linked to it.
 * Refresh mode (lab:seed-catalog --refresh) replaces the content of a seeded template ONLY while it is still `needs_review` AND its live content
 * still matches the fingerprint stored at seeding (seed_hash), i.e. nobody edited or signed it off; the template version is then incremented.
 * Linking a pre-existing `lab` test (histopathology, PBF, culture ...) changes its kind to `narrative` so the narrative editor opens, but only when
 * the test has no order lines yet (a test already in use is skipped and reported, so open work never changes sheet type) and no template yet.
 * Everything is stored review_status = 'needs_review' (docs/catalog-review-checklist.md). English only; no patient data and no numeric normal limits.
 * Uses the query builder only; every query is scoped by company_id.
 */
class NarrativeTemplateSeeder
{
    public const REVIEW_PREFIX = 'Seeded draft (needs clinical review before use). ';

    /** template data files, in sort order (modalities = the generic CT / MRI / fluoroscopy / nuclear / mammography / DEXA / ultrasound / Doppler / cardiac / functional templates) */
    public const TEMPLATE_FILES = ['ultrasound', 'xray_cardiac', 'pathology', 'special', 'modalities'];

    /** @var array<string,mixed> */
    private array $stats = [];

    private string $companyId;

    private bool $refresh = false;

    /** @var array<string,string> department code => id */
    private array $depts = [];

    /** @var array<string,string> category code => id */
    private array $cats = [];

    /** @return array<string,mixed> */
    public function seedCompany(string $companyId, bool $refresh = false, bool $dryRun = false): array
    {
        if (! DB::table('companies')->where('id', $companyId)->exists()) {
            throw new \InvalidArgumentException("Company {$companyId} not found.");
        }
        $this->companyId = $companyId;
        $this->refresh = $refresh;
        $this->stats = [];
        $this->depts = [];
        $this->cats = [];

        require_once __DIR__.'/helpers.php';

        DB::beginTransaction();
        try {
            $radiology = self::radiologyData();
            $this->seedRadiologyTests($radiology);
            $order = 0;
            foreach (self::TEMPLATE_FILES as $file) {
                foreach (require __DIR__."/{$file}.php" as $tpl) {
                    $this->seedTemplate($tpl, ++$order * 10);
                }
            }
            $this->linkRadiologyTemplates($radiology['tests']);
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->stats;
    }

    /**
     * Radiology & Imaging catalog data: the base 29 tests (radiology_tests.php) plus the catalog expansion (Catalog/expansion/radiology.php:
     * CT / MRI / fluoroscopy / nuclear referral studies, mammography, DEXA, ultrasound / Doppler / X-ray / cardiac / functional variants).
     *
     * @return array{categories: array<string,string>, tests: list<array>, alias_add: array<string,list<string>>, prep_add: array<string,string>}
     */
    public static function radiologyData(): array
    {
        require_once __DIR__.'/helpers.php';
        $base = require __DIR__.'/radiology_tests.php';
        $exp = require dirname(__DIR__).'/Catalog/expansion/radiology.php';

        return ['categories' => $base['categories'] + $exp['categories'], 'tests' => array_merge($base['tests'], $exp['tests']), 'alias_add' => $exp['alias_add'] ?? [], 'prep_add' => $exp['prep_add'] ?? []];
    }

    /** every template definition (all files), for tests and tooling */
    public static function definitions(): array
    {
        require_once __DIR__.'/helpers.php';
        $all = [];
        foreach (self::TEMPLATE_FILES as $file) {
            $all = array_merge($all, require __DIR__."/{$file}.php");
        }

        return $all;
    }

    private function bump(string $k, int $n = 1): void
    {
        $this->stats[$k] = ($this->stats[$k] ?? 0) + $n;
    }

    private function uuid(): string
    {
        return Str::uuid7()->toString();
    }

    private function dept(string $code): ?string
    {
        if (array_key_exists($code, $this->depts)) {
            return $this->depts[$code];
        }
        $id = DB::table('departments')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->whereNull('deleted_at')->value('id');
        if (! $id && $code === 'RAD') {
            $id = $this->uuid();
            DB::table('departments')->insert(['id' => $id, 'company_id' => $this->companyId, 'code' => 'RAD', 'name' => 'Radiology & Imaging',
                'sort_order' => ((int) DB::table('departments')->where('company_id', $this->companyId)->max('sort_order')) + 10]);
            $this->bump('narrative_departments');
        }

        return $this->depts[$code] = $id;
    }

    // ------------------------------------------------------------------ radiology catalog tests

    private function seedRadiologyTests(array $data): void
    {
        $radId = $this->dept('RAD');
        $so = 0;
        foreach ($data['categories'] as $code => $name) {
            $id = DB::table('test_categories')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->whereNull('deleted_at')->value('id');
            if (! $id) {
                $id = $this->uuid();
                DB::table('test_categories')->insert(['id' => $id, 'company_id' => $this->companyId, 'department_id' => $radId, 'code' => $code, 'name' => $name, 'sort_order' => ++$so * 10]);
                $this->bump('narrative_categories');
            }
            $this->cats[$code] = $id;
        }

        $sort = (int) DB::table('tests')->where('company_id', $this->companyId)->max('sort_order');
        foreach ($data['tests'] as $t) {
            $sort += 10;
            $exists = DB::table('tests')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($t['code'])])->whereNull('deleted_at')->value('id');
            $nameTaken = ! $exists && DB::table('tests')->where('company_id', $this->companyId)->whereRaw('lower(name) = ?', [mb_strtolower($t['name'])])->whereNull('deleted_at')->exists();
            if ($nameTaken) {
                $this->bump('narrative_radiology_tests_name_taken');

                continue;
            }
            if (! $exists) {
                $exists = $this->uuid();
                DB::table('tests')->insert([
                    'id' => $exists, 'company_id' => $this->companyId, 'department_id' => $radId, 'category_id' => $this->cats[$t['cat']], 'code' => $t['code'], 'name' => $t['name'],
                    'applicable_sex' => $t['sex'] ?? 'any', 'tat_hours' => $t['tat'], 'fasting_required' => (bool) ($t['fast'] ?? false), 'preparation' => $t['prep'] ?? null,
                    'is_outsourced' => (bool) ($t['out'] ?? false), 'base_price' => 0, 'sort_order' => $sort, 'kind' => $t['kind'],
                ]);
                $this->bump('narrative_radiology_tests');
            } elseif ($this->refresh) {
                // data audit: corrected names / sex restrictions of seeded imaging tests reach existing companies (a name already used by another test is left alone)
                $clash = DB::table('tests')->where('company_id', $this->companyId)->where('id', '<>', $exists)->whereNull('deleted_at')->whereRaw('lower(name) = ?', [mb_strtolower($t['name'])])->exists();
                $n = DB::table('tests')->where('id', $exists)->where(fn ($q) => $q->where('name', '<>', $t['name'])->orWhere('applicable_sex', '<>', $t['sex'] ?? 'any'))
                    ->update(['name' => $clash ? DB::raw('name') : $t['name'], 'applicable_sex' => $t['sex'] ?? 'any', 'updated_at' => now()]);
                $n === 0 || $this->bump('narrative_radiology_tests_updated');
            }
            $this->addAliases($exists, $t['alias'] ?? []);
        }
        foreach ($data['prep_add'] ?? [] as $code => $text) {
            $n = DB::table('tests')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->whereNull('deleted_at')->whereNull('preparation')->update(['preparation' => $text, 'updated_at' => now()]);
            $this->bump('narrative_radiology_prep_filled', $n);
        }
        foreach ($data['alias_add'] ?? [] as $code => $aliases) {
            $id = DB::table('tests')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->whereNull('deleted_at')->value('id');
            if ($id) {
                $this->addAliases($id, $aliases);
            }
        }
    }

    /** @param  list<string>  $aliases */
    private function addAliases(string $testId, array $aliases): void
    {
        foreach (array_unique($aliases) as $alias) {
            $taken = DB::table('test_aliases')->where('company_id', $this->companyId)->whereRaw('lower(alias) = ?', [mb_strtolower($alias)])->exists()
                || DB::table('tests')->where('company_id', $this->companyId)->whereNull('deleted_at')->where(fn ($q) => $q->whereRaw('lower(code) = ?', [mb_strtolower($alias)])->orWhereRaw('lower(name) = ?', [mb_strtolower($alias)]))->exists();
            if (! $taken) {
                DB::table('test_aliases')->insert(['id' => $this->uuid(), 'company_id' => $this->companyId, 'test_id' => $testId, 'alias' => $alias]);
                $this->bump('narrative_aliases');
            }
        }
    }

    /** link every imaging test that names a template ('tpl') to it, after the templates exist (same rules as linkTests: lab-owned templates are skipped) */
    private function linkRadiologyTemplates(array $tests): void
    {
        $byTemplate = [];
        foreach ($tests as $t) {
            if (isset($t['tpl'])) {
                $byTemplate[$t['tpl']][] = $t['code'];
            }
        }
        foreach ($byTemplate as $tplCode => $codes) {
            $tpl = DB::table('narrative_templates')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($tplCode)])->whereNull('deleted_at')->first(['id', 'seed_hash']);
            if (! $tpl || $tpl->seed_hash === null) {
                $this->bump('narrative_radiology_template_missing', count($codes));

                continue;
            }
            $this->linkTests($tpl->id, $codes);
        }
    }

    // ------------------------------------------------------------------ templates

    private function seedTemplate(array $tpl, int $sortOrder): void
    {
        $deptId = $tpl['dept'] === null ? null : $this->dept($tpl['dept']);
        $sections = $this->normaliseSections($tpl['sections']);
        $description = self::REVIEW_PREFIX.($tpl['desc'] ?? '');
        $hash = $this->fingerprint($tpl['name'], $tpl['modality'], $description, $tpl['impression'], $tpl['recommendation'], $sections);

        $row = DB::table('narrative_templates')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($tpl['code'])])->orderByRaw('deleted_at IS NOT NULL')->first();

        if ($row && $row->deleted_at !== null) {
            $this->bump('narrative_templates_skipped_deleted'); // the lab deleted it: never resurrect

            return;
        }

        if (! $row) {
            $id = $this->uuid();
            DB::table('narrative_templates')->insert([
                'id' => $id, 'company_id' => $this->companyId, 'department_id' => $deptId, 'code' => $tpl['code'], 'name' => $tpl['name'], 'modality' => $tpl['modality'],
                'description' => $description, 'impression_default' => $tpl['impression'], 'recommendation_default' => $tpl['recommendation'], 'language' => 'en', 'version' => 1,
                'sort_order' => $sortOrder, 'is_active' => true, 'review_status' => 'needs_review', 'seed_hash' => $hash,
            ]);
            $this->insertSections($id, $sections);
            $this->bump('narrative_templates');
            $this->bump('narrative_sections', count($sections));
            $this->stats['narrative_templates_by_modality'][$tpl['modality']] = ($this->stats['narrative_templates_by_modality'][$tpl['modality']] ?? 0) + 1;
        } elseif ($row->seed_hash === null) {
            $this->bump('narrative_templates_skipped_lab_owned'); // same code created by the lab: leave it and do not link tests to it

            return;
        } elseif ($this->refresh) {
            $this->refreshTemplate($row, $tpl, $description, $sections, $hash, $deptId);
        } else {
            $this->bump('narrative_templates_existing');
        }

        $this->linkTests($row->id ?? $id, $tpl['tests']);
    }

    private function refreshTemplate(object $row, array $tpl, string $description, array $sections, string $hash, ?string $deptId): void
    {
        if ($row->seed_hash === $hash) {
            return; // already current
        }
        $liveSections = DB::table('narrative_template_sections')->where('template_id', $row->id)->orderBy('sort_order')->get()->map(fn ($s) => [
            'key' => $s->key, 'title' => $s->title, 'default' => $s->default_text, 'type' => $s->field_type, 'unit' => $s->unit,
            'options' => $s->options === null ? null : json_decode($s->options, true), 'required' => (bool) $s->required,
        ])->all();
        $live = $this->fingerprint($row->name, $row->modality, (string) $row->description, $row->impression_default, $row->recommendation_default, $this->normaliseSections($liveSections));
        if ($row->review_status !== 'needs_review' || $live !== $row->seed_hash) {
            $this->bump('narrative_templates_skipped_edited'); // edited or signed off by the lab: never overwritten

            return;
        }
        DB::table('narrative_template_sections')->where('template_id', $row->id)->delete();
        $this->insertSections($row->id, $sections);
        DB::table('narrative_templates')->where('id', $row->id)->update([
            'name' => $tpl['name'], 'modality' => $tpl['modality'], 'description' => $description, 'impression_default' => $tpl['impression'],
            'recommendation_default' => $tpl['recommendation'], 'department_id' => $deptId, 'version' => $row->version + 1, 'seed_hash' => $hash, 'updated_at' => now(),
        ]);
        $this->bump('narrative_templates_updated');
    }

    private function insertSections(string $templateId, array $sections): void
    {
        foreach ($sections as $i => $s) {
            DB::table('narrative_template_sections')->insert([
                'id' => $this->uuid(), 'company_id' => $this->companyId, 'template_id' => $templateId, 'key' => $s['key'], 'title' => $s['title'], 'default_text' => $s['default'],
                'field_type' => $s['type'], 'unit' => $s['unit'], 'options' => $s['options'] === null ? null : json_encode($s['options'], JSON_UNESCAPED_UNICODE),
                'sort_order' => ($i + 1) * 10, 'required' => $s['required'],
            ]);
        }
    }

    /** @param  list<string>  $codes */
    private function linkTests(string $templateId, array $codes): void
    {
        foreach ($codes as $code) {
            $t = DB::table('tests')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->whereNull('deleted_at')->first(['id', 'kind', 'narrative_template_id']);
            if (! $t) {
                $this->bump('narrative_tests_missing');

                continue;
            }
            if ($t->narrative_template_id !== null) {
                continue; // already linked (by us earlier, or by the lab to a template of its choice)
            }
            $update = ['narrative_template_id' => $templateId, 'updated_at' => now()];
            if ($t->kind === 'lab') {
                if (DB::table('order_items')->where('company_id', $this->companyId)->where('test_id', $t->id)->exists()) {
                    $this->bump('narrative_tests_skipped_in_use'); // keeps its analyte sheet; open work never changes type

                    continue;
                }
                $update['kind'] = 'narrative';
                $this->bump('narrative_tests_kind_switched');
            }
            DB::table('tests')->where('id', $t->id)->update($update);
            $this->bump('narrative_tests_linked');
        }
    }

    // ------------------------------------------------------------------ normalisation / fingerprint

    /** @return list<array<string,mixed>> */
    private function normaliseSections(array $sections): array
    {
        return array_values(array_map(fn ($s) => [
            'key' => $s['key'], 'title' => $s['title'], 'default' => $s['default'] === '' ? null : $s['default'], 'type' => $s['type'],
            'unit' => ($s['unit'] ?? '') === '' ? null : $s['unit'], 'options' => $s['options'] ?? null, 'required' => (bool) $s['required'],
        ], $sections));
    }

    private function fingerprint(string $name, string $modality, string $description, ?string $impression, ?string $recommendation, array $sections): string
    {
        return hash('sha256', json_encode([$name, $modality, $description, $impression, $recommendation, $sections], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
