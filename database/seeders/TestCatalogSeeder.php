<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the standard pathology test catalog for one company (or every company).
 * Create-if-missing only: existing rows (matched on natural keys) are never overwritten, so lab edits survive re-runs.
 * Uses the query builder (no Eloquent models). Prices are NOT seeded (tests.base_price/packages.price stay 0, no price_list_items).
 * Every reference range is stored with condition='needs_review' - a pathologist must sign off (docs/catalog-review-checklist.md).
 */
class TestCatalogSeeder extends Seeder
{
    /** @var array<string,int> */
    private array $stats = [];

    private int $companyId;

    private array $cache = [];

    public function run(?int $companyId = null): array
    {
        $ids = $companyId ? [$companyId] : DB::table('companies')->whereNull('deleted_at')->pluck('id')->all();
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $this->seedCompany((int) $id);
        }

        return $out;
    }

    public function seedCompany(int $companyId): array
    {
        if (! DB::table('companies')->where('id', $companyId)->exists()) {
            throw new \InvalidArgumentException("Company {$companyId} not found.");
        }
        $this->companyId = $companyId;
        $this->stats = [];
        $this->cache = ['test_sort' => 0];

        require_once __DIR__.'/Catalog/helpers.php';
        $masters = require __DIR__.'/Catalog/masters.php';
        $files = ['hematology', 'chemistry', 'immunology', 'endocrinology', 'tumor_markers', 'microbiology', 'urine_stool', 'histopathology', 'molecular', 'toxicology'];

        DB::transaction(function () use ($masters, $files) {
            $this->seedMasters($masters);
            foreach ($files as $f) {
                foreach (require __DIR__."/Catalog/{$f}.php" as $test) {
                    $this->seedTest($test);
                }
            }
            foreach (require __DIR__.'/Catalog/packages.php' as $pkg) {
                $this->seedPackage($pkg);
            }
        });

        $this->stats['company_id'] = $companyId;

        return $this->stats;
    }

    private function bump(string $k): void
    {
        $this->stats[$k] = ($this->stats[$k] ?? 0) + 1;
    }

    /** find-or-create a row on a lower(col) natural key within the company */
    private function firstOrCreate(string $table, string $col, string $value, array $attrs, string $stat): int
    {
        $key = "$table|".mb_strtolower($value);
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $id = DB::table($table)->where('company_id', $this->companyId)->whereRaw("lower($col) = ?", [mb_strtolower($value)])
            ->whereNull('deleted_at')->value('id');
        if (! $id) {
            $id = DB::table($table)->insertGetId(['company_id' => $this->companyId, $col => $value] + $attrs);
            $this->bump($stat);
        }

        return $this->cache[$key] = (int) $id;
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
        $deptId = (int) DB::table('test_categories')->where('id', $catId)->value('department_id');
        $sampleId = $this->cache['sample_types|'.mb_strtolower($t['sample'])] ?? throw new \RuntimeException("Unknown sample {$t['sample']} for {$t['code']}");
        $contId = $t['cont'] ? ($this->cache['containers|'.mb_strtolower($t['cont'])] ?? throw new \RuntimeException("Unknown container {$t['cont']} for {$t['code']}")) : null;
        $methodId = ! empty($t['method']) ? $this->firstOrCreate('methods', 'name', $t['method'], [], 'methods') : null;

        $testId = DB::table('tests')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($t['code'])])
            ->whereNull('deleted_at')->value('id');
        $isNew = ! $testId;
        if ($isNew) {
            $testId = DB::table('tests')->insertGetId([
                'company_id' => $this->companyId, 'department_id' => $deptId, 'category_id' => $catId,
                'code' => $t['code'], 'name' => $t['name'], 'short_name' => $t['short'] ?? null,
                'sample_type_id' => $sampleId, 'container_id' => $contId, 'method_id' => $methodId,
                'applicable_sex' => $t['sex'] ?? 'any', 'sample_volume_ml' => $t['vol'] ?? null,
                'tat_hours' => $t['tat'], 'fasting_required' => (bool) ($t['fast'] ?? false), 'preparation' => $t['prep'] ?? null,
                'base_price' => 0, 'is_outsourced' => (bool) ($t['out'] ?? false),
                'sort_order' => ++$this->cache['test_sort'] * 10,
            ]);
            $this->bump('tests');
        } else {
            $this->cache['test_sort'] = ($this->cache['test_sort'] ?? 0) + 1;
        }
        $this->cache['test|'.mb_strtolower($t['code'])] = (int) $testId;
        $this->stats['tests_by_dept'][DB::table('departments')->where('id', $deptId)->value('code')] =
            ($this->stats['tests_by_dept'][DB::table('departments')->where('id', $deptId)->value('code')] ?? 0) + 1;

        foreach (array_unique($t['alias'] ?? []) as $alias) {
            $exists = DB::table('test_aliases')->where('test_id', $testId)->whereRaw('lower(alias) = ?', [mb_strtolower($alias)])->exists();
            if (! $exists) {
                DB::table('test_aliases')->insert(['company_id' => $this->companyId, 'test_id' => $testId, 'alias' => $alias]);
                $this->bump('aliases');
            }
        }

        $order = 0;
        foreach ($t['params'] as $p) {
            $this->seedParam($testId, $p, null, $order);
        }
    }

    private function seedParam(int $testId, array $p, ?int $parentId, int &$order): void
    {
        $order += 10;
        $unitId = ! empty($p['unit']) ? $this->firstOrCreate('units', 'code', $p['unit'], [], 'units') : null;
        $id = DB::table('test_parameters')->where('test_id', $testId)->whereRaw('lower(code) = ?', [mb_strtolower($p['code'])])->whereNull('deleted_at')->value('id');
        $isNew = ! $id;
        if ($isNew) {
            $id = DB::table('test_parameters')->insertGetId([
                'company_id' => $this->companyId, 'test_id' => $testId, 'parent_id' => $parentId, 'kind' => $p['kind'],
                'code' => $p['code'], 'name' => $p['name'], 'unit_id' => $unitId,
                'result_type' => $p['kind'] === 'heading' ? null : $p['type'],
                'decimals' => $p['dec'] ?? null, 'formula' => $p['formula'] ?? null,
                'sort_order' => $order, 'is_reportable' => $p['reportable'] ?? true,
            ]);
            $this->bump($p['kind'] === 'heading' ? 'headings' : 'parameters');
        }
        if ($p['kind'] === 'heading') {
            foreach ($p['children'] as $c) {
                $this->seedParam($testId, $c, (int) $id, $order);
            }

            return;
        }
        if (! $isNew) {
            return;
        }
        foreach ($p['options'] ?? [] as $i => $opt) {
            $abn = str_starts_with($opt, '!');
            DB::table('parameter_options')->insert([
                'company_id' => $this->companyId, 'parameter_id' => $id, 'label' => ltrim($opt, '!'), 'is_abnormal' => $abn, 'sort_order' => ($i + 1) * 10,
            ]);
            $this->bump('options');
        }
        foreach ($p['ranges'] as $r) {
            DB::table('reference_ranges')->insert($this->parseRange((int) $id, $r));
            $this->bump('reference_ranges');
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

    private function parseRange(int $paramId, string $r): array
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

    private function seedPackage(array $pkg): void
    {
        [$code, $name, $desc, $codes] = $pkg;
        $id = DB::table('packages')->where('company_id', $this->companyId)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->whereNull('deleted_at')->value('id');
        if (! $id) {
            $id = DB::table('packages')->insertGetId(['company_id' => $this->companyId, 'code' => $code, 'name' => $name, 'description' => $desc, 'price' => 0]);
            $this->bump('packages');
        }
        foreach ($codes as $i => $tc) {
            $tid = $this->cache['test|'.mb_strtolower($tc)] ?? throw new \RuntimeException("Package $code references unknown test $tc");
            $n = DB::table('package_items')->where('package_id', $id)->where('test_id', $tid)->doesntExist();
            if ($n) {
                DB::table('package_items')->insert(['company_id' => $this->companyId, 'package_id' => $id, 'test_id' => $tid, 'sort_order' => ($i + 1) * 10]);
                $this->bump('package_items');
            }
        }
    }
}
