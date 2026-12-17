<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds the standard pathology test catalog for one company (or every company).
 * Default mode is create-if-missing only: existing rows (matched on natural keys) are never overwritten, so lab edits survive re-runs.
 * Refresh mode (lab:seed-catalog --refresh) additionally updates seeder-owned rows IN PLACE (matched on natural keys: test code,
 * parameter code within test, option label, alias, package code) so catalog corrections reach already-seeded companies:
 *  - rows the lab added itself (extra tests / parameters / options / aliases / ranges) are never deleted; only rows listed in Catalog/retired.php are removed;
 *  - reference ranges are replaced only for parameters whose live ranges are all still condition='needs_review'. If a pathologist has signed off
 *    (condition cleared) or edited any range of that parameter, the parameter's ranges are left alone and counted in ranges_skipped_signed_off;
 *  - replaced ranges are soft-deleted (results keep their FK snapshot), never hard-deleted; is_active / sort_order are never touched; prices are only filled in where unpriced.
 * Prices (Catalog/prices.php, REFERENCE prices derived from public competitor list prices, to be reviewed by the lab): a company price list
 * "Standard (Chughtai-reference)" gets one price_list_items row per priced test, and tests.base_price is set - but ONLY for tests that are still
 * unpriced (base_price = 0) and only for list rows that do not exist yet. A price the lab typed is never overwritten, with or without --refresh.
 * Uses the query builder (no Eloquent models). Packages are not priced (their contents differ between labs).
 * Every reference range is stored with condition='needs_review' - a pathologist must sign off (docs/catalog-review-checklist.md).
 */
class TestCatalogSeeder extends Seeder
{
    /** @var array<string,mixed> */
    private array $stats = [];

    private string $companyId;

    private array $cache = [];

    private bool $refresh = false;

    private bool $dryRun = false;

    private array $retired = [];

    /** @return array<int,array> */
    public function run(?string $companyId = null, bool $refresh = false, bool $dryRun = false): array
    {
        $this->refresh = $refresh;
        $this->dryRun = $dryRun;
        $ids = $companyId ? [$companyId] : DB::table('companies')->whereNull('deleted_at')->pluck('id')->all();
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $this->seedCompany($id, $refresh, $dryRun);
        }

        return $out;
    }

    public function seedCompany(string $companyId, bool $refresh = false, bool $dryRun = false): array
    {
        $this->refresh = $refresh;
        $this->dryRun = $dryRun;
        if (! DB::table('companies')->where('id', $companyId)->exists()) {
            throw new \InvalidArgumentException("Company {$companyId} not found.");
        }
        $this->companyId = $companyId;
        $this->stats = [];
        $this->cache = ['test_sort' => 0];

        require_once __DIR__.'/Catalog/helpers.php';
        $this->retired = require __DIR__.'/Catalog/retired.php';
        $masters = require __DIR__.'/Catalog/masters.php';
        $files = ['hematology', 'chemistry', 'immunology', 'endocrinology', 'tumor_markers', 'microbiology', 'urine_stool', 'histopathology', 'molecular', 'toxicology'];

        DB::beginTransaction();
        try {
            $this->seedMasters($masters);
            foreach ($files as $f) {
                foreach (require __DIR__."/Catalog/{$f}.php" as $test) {
                    $this->seedTest($test);
                }
            }
            foreach (require __DIR__.'/Catalog/packages.php' as $pkg) {
                $this->seedPackage($pkg);
            }
            $this->seedPrices(require __DIR__.'/Catalog/prices.php');
            $this->dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->stats['company_id'] = $companyId;
        $this->stats['mode'] = ($refresh ? 'refresh' : 'create-if-missing').($dryRun ? ' (dry run, rolled back)' : '');

        return $this->stats;
    }

    /** insert one row with a fresh UUID v7 primary key (generated here, no DB default) and return that id */
    private function insertRow(string $table, array $row): string
    {
        $id = Str::uuid7()->toString();
        DB::table($table)->insert(['id' => $id] + $row);

        return $id;
    }

    private function bump(string $k): void
    {
        $this->stats[$k] = ($this->stats[$k] ?? 0) + 1;
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }
        if ($a === null || $b === null) {
            return $a === $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 1e-9;
        }

        return (string) $a === (string) $b;
    }

    /** refresh mode: update changed columns of a seeder-owned row in place; returns true if anything changed */
    private function syncRow(string $table, string $id, array $attrs, string $stat): bool
    {
        $row = DB::table($table)->where('id', $id)->first();
        $diff = [];
        foreach ($attrs as $col => $val) {
            if (! $this->same($row->$col ?? null, $val)) {
                $diff[$col] = $val;
            }
        }
        if (! $diff) {
            return false;
        }
        DB::table($table)->where('id', $id)->update($diff + ['updated_at' => now()]);
        $this->bump($stat);

        return true;
    }

    /** find-or-create a row on a lower(col) natural key within the company */
    private function firstOrCreate(string $table, string $col, string $value, array $attrs, string $stat): string
    {
        $key = "$table|".mb_strtolower($value);
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $id = DB::table($table)->where('company_id', $this->companyId)->whereRaw("lower($col) = ?", [mb_strtolower($value)])
            ->whereNull('deleted_at')->value('id');
        if (! $id) {
            $id = $this->insertRow($table, ['company_id' => $this->companyId, $col => $value] + $attrs);
            $this->bump($stat);
        }

        return $this->cache[$key] = $id;
    }

    private function seedMasters(array $m): void
    {
        $so = 0;
        foreach ($m['departments'] as $code => $name) {
            $this->firstOrCreate('departments', 'code', $code, ['name' => $name, 'sort_order' => ++$so * 10], 'departments');
        }
        $so = 0;
        foreach ($m['categories'] as $code => [$dept, $name]) {
            $this->firstOrCreate('test_categories', 'code', $code,
                ['department_id' => $this->cache['departments|'.mb_strtolower($dept)], 'name' => $name, 'sort_order' => ++$so * 10], 'categories');
        }
        foreach ($m['sample_types'] as $code => $name) {
            $this->firstOrCreate('sample_types', 'code', $code, ['name' => $name], 'sample_types');
        }
        foreach ($m['containers'] as $code => [$name, $cap, $additive, $vol]) {
            $this->firstOrCreate('containers', 'code', $code, ['name' => $name, 'cap_colour' => $cap, 'additive' => $additive, 'volume_ml' => $vol], 'containers');
        }
    }

    private function seedTest(array $t): void
    {
        $catKey = 'test_categories|'.mb_strtolower($t['cat']);
        $catId = $this->cache[$catKey] ?? throw new \RuntimeException("Unknown category {$t['cat']} for {$t['code']}");
        $deptId = DB::table('test_categories')->where('id', $catId)->value('department_id');
        $sampleId = $t['sample'] ? ($this->cache['sample_types|'.mb_strtolower($t['sample'])] ?? throw new \RuntimeException("Unknown sample {$t['sample']} for {$t['code']}")) : null;
        $contId = $t['cont'] ? ($this->cache['containers|'.mb_strtolower($t['cont'])] ?? throw new \RuntimeException("Unknown container {$t['cont']} for {$t['code']}")) : null;
        $methodId = ! empty($t['method']) ? $this->firstOrCreate('methods', 'name', $t['method'], [], 'methods') : null;

        $attrs = [
            'department_id' => $deptId, 'category_id' => $catId, 'name' => $t['name'], 'short_name' => $t['short'] ?? null,
            'sample_type_id' => $sampleId, 'container_id' => $contId, 'method_id' => $methodId,
            'applicable_sex' => $t['sex'] ?? 'any', 'sample_volume_ml' => $t['vol'] ?? null,
            'tat_hours' => $t['tat'], 'fasting_required' => (bool) ($t['fast'] ?? false), 'preparation' => $t['prep'] ?? null,
            'is_outsourced' => (bool) ($t['out'] ?? false),
        ];
        $testId = DB::table('tests')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($t['code'])])
            ->whereNull('deleted_at')->value('id');
        $isNew = ! $testId;
        if ($isNew) {
            $testId = $this->insertRow('tests', [
                'company_id' => $this->companyId, 'code' => $t['code'], 'base_price' => 0,
                'sort_order' => ++$this->cache['test_sort'] * 10,
            ] + $attrs);
            $this->bump('tests');
        } else {
            $this->cache['test_sort'] = ($this->cache['test_sort'] ?? 0) + 1;
            if ($this->refresh) {
                // seed null never wipes lab-entered text / method / volume; sample + container are authoritative (catalog corrections)
                foreach (['short_name', 'method_id', 'sample_volume_ml', 'preparation'] as $keep) {
                    if ($attrs[$keep] === null) {
                        unset($attrs[$keep]);
                    }
                }
                $this->syncRow('tests', $testId, $attrs, 'tests_updated');
            }
        }
        $this->cache['test|'.mb_strtolower($t['code'])] = $testId;
        $this->cache['current_category'] = mb_strtolower($t['cat']);
        $deptCode = $this->cache['dept_code|'.$deptId] ??= DB::table('departments')->where('id', $deptId)->value('code');
        $this->stats['tests_by_dept'][$deptCode] = ($this->stats['tests_by_dept'][$deptCode] ?? 0) + 1;

        foreach (array_unique($t['alias'] ?? []) as $alias) {
            $exists = DB::table('test_aliases')->where('test_id', $testId)->whereRaw('lower(alias) = ?', [mb_strtolower($alias)])->exists();
            if (! $exists) {
                $this->insertRow('test_aliases', ['company_id' => $this->companyId, 'test_id' => $testId, 'alias' => $alias]);
                $this->bump('aliases');
            }
        }
        if ($this->refresh) {
            foreach ($this->retired['aliases'][$t['code']] ?? [] as $alias) {
                // never remove an alias the corrected catalog itself still defines for this test
                if (in_array(mb_strtolower($alias), array_map('mb_strtolower', $t['alias'] ?? []), true)) {
                    continue;
                }
                $n = DB::table('test_aliases')->where('test_id', $testId)->whereRaw('lower(alias) = ?', [mb_strtolower($alias)])->delete();
                $this->stats['aliases_removed'] = ($this->stats['aliases_removed'] ?? 0) + $n;
            }
        }

        $order = 0;
        foreach ($t['params'] as $p) {
            $this->seedParam($testId, $p, null, $order, $t['code']);
        }
    }

    private function seedParam(string $testId, array $p, ?string $parentId, int &$order, string $testCode): void
    {
        $order += 10;
        $unitId = ! empty($p['unit']) ? $this->firstOrCreate('units', 'code', $p['unit'], [], 'units') : null;
        $attrs = [
            'parent_id' => $parentId, 'kind' => $p['kind'], 'name' => $p['name'], 'unit_id' => $unitId,
            'result_type' => $p['kind'] === 'heading' ? null : $p['type'],
            'decimals' => $p['dec'] ?? null, 'formula' => $p['formula'] ?? null,
            'sort_order' => $order, 'is_reportable' => $p['reportable'] ?? true,
        ];
        $id = DB::table('test_parameters')->where('test_id', $testId)->whereRaw('lower(code) = ?', [mb_strtolower($p['code'])])->whereNull('deleted_at')->value('id');
        $isNew = ! $id;
        $default = $p['kind'] === 'parameter' ? $this->qualitativeDefault($p) : null;
        if ($isNew) {
            $id = $this->insertRow('test_parameters', ['company_id' => $this->companyId, 'test_id' => $testId, 'code' => $p['code']] + $attrs
                + ($default === null ? [] : ['allow_default' => true, 'default_value' => $default]));
            $this->bump($p['kind'] === 'heading' ? 'headings' : 'parameters');
            $default === null || $this->bump('defaults');
        } elseif ($this->refresh) {
            $this->syncRow('test_parameters', $id, $attrs, $p['kind'] === 'heading' ? 'headings_updated' : 'parameters_updated');
            // a default is only ever ADDED to a parameter that has none: a lab's own choice (or removal) is never overwritten
            if ($default !== null && DB::table('test_parameters')->where('id', $id)->whereNull('default_value')->where('allow_default', false)->update(['allow_default' => true, 'default_value' => $default])) {
                $this->bump('defaults');
            }
        }
        if ($p['kind'] === 'heading') {
            foreach ($p['children'] as $c) {
                $this->seedParam($testId, $c, $id, $order, $testCode);
            }

            return;
        }
        if (! $isNew && ! $this->refresh) {
            return;
        }
        $this->seedOptions($id, $p, $isNew, $testCode);
        $this->seedRanges($id, $p['ranges'], $isNew);
    }

    /**
     * Prefilled "normal" text, only for urinalysis and stool option parameters whose printed normal is one of the options
     * (e.g. Pale yellow, Clear, Negative). Serology, microbiology and drug screens are NEVER prefilled; numeric analytes never.
     * The result sheet keeps a prefilled value as `draft` until the technician confirms the section.
     */
    private function qualitativeDefault(array $p): ?string
    {
        if (($p['type'] ?? null) !== 'option' || ! in_array($this->cache['current_category'] ?? '', ['urs-urn', 'urs-stl'], true) || count($p['ranges'] ?? []) !== 1) {
            return null;
        }

        $normal = explode('|', $p['ranges'][0], 2)[1] ?? null;
        if ($normal === null || $normal === '') {
            return null;
        }

        foreach ($p['options'] ?? [] as $opt) {
            if (! str_starts_with($opt, '!') && mb_strtolower($opt) === mb_strtolower($normal)) {
                return ltrim($opt, '!');
            }
        }

        return null;
    }

    private function seedOptions(string $paramId, array $p, bool $isNew, string $testCode): void
    {
        $options = $p['type'] === 'option' ? ($p['options'] ?? []) : [];
        if (! $isNew) {
            // refresh only: remove options the catalog retired, and every option of a parameter that is no longer an option parameter
            if ($p['type'] !== 'option') {
                $n = DB::table('parameter_options')->where('parameter_id', $paramId)->delete();
            } else {
                $retired = array_map('mb_strtolower', $this->retired['options'][$testCode.'.'.$p['code']] ?? []);
                $n = $retired ? DB::table('parameter_options')->where('parameter_id', $paramId)->whereIn(DB::raw('lower(label)'), $retired)->delete() : 0;
            }
            if ($n) {
                $this->stats['options_removed'] = ($this->stats['options_removed'] ?? 0) + $n;
            }
        }
        foreach ($options as $i => $opt) {
            $label = ltrim($opt, '!');
            $abn = str_starts_with($opt, '!');
            $row = $isNew ? null : DB::table('parameter_options')->where('parameter_id', $paramId)->whereRaw('lower(label) = ?', [mb_strtolower($label)])->first();
            if (! $row) {
                $this->insertRow('parameter_options', [
                    'company_id' => $this->companyId, 'parameter_id' => $paramId, 'label' => $label, 'is_abnormal' => $abn, 'sort_order' => ($i + 1) * 10,
                ]);
                $this->bump($isNew ? 'options' : 'options_added');
            } else {
                $this->syncRow('parameter_options', $row->id, ['is_abnormal' => $abn, 'sort_order' => ($i + 1) * 10], 'options_updated');
            }
        }
    }

    private function rangeKey(array $r): string
    {
        $n = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');

        return implode('|', [$r['sex'], (int) $r['age_min_days'], $r['age_max_days'] === null ? '' : (int) $r['age_max_days'],
            $n($r['low']), $n($r['high']), $n($r['critical_low']), $n($r['critical_high']), (string) $r['text_range']]);
    }

    private function seedRanges(string $paramId, array $ranges, bool $isNew): void
    {
        $desired = array_map(fn ($r) => $this->parseRange($paramId, $r), $ranges);
        if (! $isNew) {
            $live = DB::table('reference_ranges')->where('parameter_id', $paramId)->whereNull('deleted_at')->get();
            if ($live->contains(fn ($r) => $r->condition !== 'needs_review')) {
                $this->bump('ranges_skipped_signed_off'); // signed off / lab-edited: the lab owns this parameter's ranges now

                return;
            }
            $liveKeys = $live->map(fn ($r) => $this->rangeKey((array) $r))->sort()->values()->all();
            $wantKeys = collect($desired)->map(fn ($r) => $this->rangeKey($r))->sort()->values()->all();
            if ($liveKeys === $wantKeys) {
                return;
            }
            if ($live->isNotEmpty()) {
                // soft delete first (exclusion constraint ignores deleted rows); results keep their reference_range_id snapshot
                DB::table('reference_ranges')->whereIn('id', $live->pluck('id'))->update(['deleted_at' => now(), 'updated_at' => now()]);
            }
            $this->bump('ranges_replaced_params');
        }
        foreach ($desired as $r) {
            DB::table('reference_ranges')->insert(['id' => Str::uuid7()->toString()] + $r);
            $this->bump($isNew ? 'reference_ranges' : 'ranges_inserted');
        }
    }

    private function age(string $tok): ?int
    {
        if ($tok === '') {
            return null;
        }
        $n = (int) $tok;

        return match (substr($tok, -1)) {
            'd' => $n, 'm' => $n * 30, 'y' => $n * 365, default => throw new \RuntimeException("bad age $tok"),
        };
    }

    private function parseRange(string $paramId, string $r): array
    {
        [$spec, $text] = array_pad(explode('|', $r, 2), 2, null);
        $tok = preg_split('/\s+/', trim($spec));
        [$sex, $age, $lo, $hi, $cl, $ch] = array_pad($tok, 6, '-');
        [$amin, $amax] = array_pad(explode('-', $age, 2), 2, '');
        $num = fn ($v) => $v === '-' ? null : $v;

        return [
            'company_id' => $this->companyId, 'parameter_id' => $paramId,
            'sex' => ['A' => 'any', 'M' => 'male', 'F' => 'female'][$sex] ?? throw new \RuntimeException("bad sex in '$r'"),
            'age_min_days' => $this->age($amin) ?? 0, 'age_max_days' => $this->age($amax),
            'low' => $num($lo), 'high' => $num($hi), 'critical_low' => $num($cl), 'critical_high' => $num($ch),
            'text_range' => $text, 'condition' => 'needs_review',
        ];
    }

    public const PRICE_LIST_NAME = 'Standard (Chughtai-reference)';

    /**
     * @param  array<string,int|float>  $prices  test code => PKR
     */
    private function seedPrices(array $prices): void
    {
        $listId = DB::table('price_lists')->where('company_id', $this->companyId)->whereRaw('lower(name) = ?', [mb_strtolower(self::PRICE_LIST_NAME)])->whereNull('deleted_at')->value('id');
        if (! $listId) {
            // the walk-in default list is unique per company: take it only if the lab has none yet
            $hasDefault = DB::table('price_lists')->where('company_id', $this->companyId)->where('is_default', true)->whereNull('deleted_at')->exists();
            $listId = $this->insertRow('price_lists', ['company_id' => $this->companyId, 'name' => self::PRICE_LIST_NAME, 'kind' => 'walk_in', 'is_default' => ! $hasDefault, 'is_active' => true]);
            $this->bump('price_list_created');
        }

        $listed = array_flip(DB::table('price_list_items')->where('price_list_id', $listId)->whereNotNull('test_id')->pluck('test_id')->all());

        foreach ($prices as $code => $price) {
            $testId = $this->cache['test|'.mb_strtolower((string) $code)] ?? null;
            if ($testId === null) {
                $this->bump('prices_unknown_test');

                continue;
            }

            if (! isset($listed[$testId])) {
                $this->insertRow('price_list_items', ['company_id' => $this->companyId, 'price_list_id' => $listId, 'test_id' => $testId, 'price' => $price]);
                $this->bump('price_list_items');
            }

            if (DB::table('tests')->where('id', $testId)->where('base_price', 0)->update(['base_price' => $price, 'updated_at' => now()])) {
                $this->bump('base_prices_filled');
            }
        }
    }

    private function seedPackage(array $pkg): void
    {
        [$code, $name, $desc, $codes] = $pkg;
        $id = DB::table('packages')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->whereNull('deleted_at')->value('id');
        if (! $id) {
            $id = $this->insertRow('packages', ['company_id' => $this->companyId, 'code' => $code, 'name' => $name, 'description' => $desc, 'price' => 0]);
            $this->bump('packages');
        } elseif ($this->refresh) {
            $this->syncRow('packages', $id, ['name' => $name, 'description' => $desc], 'packages_updated');
        }
        foreach ($codes as $i => $tc) {
            $tid = $this->cache['test|'.mb_strtolower($tc)] ?? throw new \RuntimeException("Package $code references unknown test $tc");
            $item = DB::table('package_items')->where('package_id', $id)->where('test_id', $tid)->first();
            if (! $item) {
                $this->insertRow('package_items', ['company_id' => $this->companyId, 'package_id' => $id, 'test_id' => $tid, 'sort_order' => ($i + 1) * 10]);
                $this->bump('package_items');
            } elseif ($this->refresh && (int) $item->sort_order !== ($i + 1) * 10) {
                DB::table('package_items')->where('id', $item->id)->update(['sort_order' => ($i + 1) * 10]);
            }
        }
        if ($this->refresh) {
            foreach ($this->retired['package_items'][$code] ?? [] as $rc) {
                if (in_array($rc, $codes, true)) {
                    continue;
                }
                $tid = DB::table('tests')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($rc)])->whereNull('deleted_at')->value('id');
                $n = $tid ? DB::table('package_items')->where('package_id', $id)->where('test_id', $tid)->delete() : 0;
                $this->stats['package_items_removed'] = ($this->stats['package_items_removed'] ?? 0) + $n;
            }
        }
    }
}
