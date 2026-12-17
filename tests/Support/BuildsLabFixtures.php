<?php

namespace Tests\Support;

use App\Models\Catalog\Package;
use App\Models\Catalog\Test;
use App\Models\Lab\Department;
use App\Models\Lab\SampleType;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\Lab\ShiftService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Str;

/** A small but realistic lab: Hematology (Hb, WBC, calculated), Biochemistry (glucose, qualitative), a package, a price list and users. */
trait BuildsLabFixtures
{
    protected function bootLab(string $name = 'Orders Lab'): array
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        $lab = $this->createLab($name);
        $lab += $this->catalog($lab);
        $lab['reception'] = $this->staff($lab, 'Receptionist');
        $lab['tech'] = $this->staff($lab, 'Technician');
        $lab['path'] = $this->staff($lab, 'Pathologist');
        $lab['manager'] = $this->staff($lab, 'Branch Manager');

        return $lab;
    }

    /** @return array<string, mixed> */
    protected function catalog(array $lab): array
    {
        return $this->asSystem(function () use ($lab) {
            $cid = $lab['company']->id;
            $hem = Department::factory()->state(['company_id' => $cid])->create(['code' => 'HEM', 'name' => 'Hematology']);
            $bio = Department::factory()->state(['company_id' => $cid])->create(['code' => 'BIO', 'name' => 'Biochemistry']);
            $edta = SampleType::factory()->state(['company_id' => $cid])->create(['code' => 'EDTA', 'name' => 'EDTA Blood']);
            $serum = SampleType::factory()->state(['company_id' => $cid])->create(['code' => 'SER', 'name' => 'Serum']);
            $purple = $this->ins('containers', ['company_id' => $cid, 'code' => 'PURPLE', 'name' => 'Purple top']);
            $red = $this->ins('containers', ['company_id' => $cid, 'code' => 'RED', 'name' => 'Red top']);

            $hb = Test::factory()->state(['company_id' => $cid, 'department_id' => $hem->id])->create(['code' => 'HB', 'name' => 'Hemoglobin', 'sample_type_id' => $edta->id, 'container_id' => $purple, 'base_price' => 300, 'tat_hours' => 4]);
            $wbc = Test::factory()->state(['company_id' => $cid, 'department_id' => $hem->id])->create(['code' => 'WBC', 'name' => 'WBC Count', 'sample_type_id' => $edta->id, 'container_id' => $purple, 'base_price' => 250, 'tat_hours' => 4]);
            $glu = Test::factory()->state(['company_id' => $cid, 'department_id' => $bio->id])->create(['code' => 'GLU', 'name' => 'Glucose Fasting', 'sample_type_id' => $serum->id, 'container_id' => $red, 'base_price' => 200, 'tat_hours' => 6]);
            $lip = Test::factory()->state(['company_id' => $cid, 'department_id' => $bio->id])->create(['code' => 'LIP', 'name' => 'Lipid Profile', 'sample_type_id' => $serum->id, 'container_id' => $red, 'base_price' => 900, 'tat_hours' => 24]);

            $units = [];
            $unit = function (?string $code) use (&$units, $cid) {
                return $code === null ? null : ($units[$code] ??= $this->ins('units', ['company_id' => $cid, 'code' => $code, 'name' => $code]));
            };
            $p = function (Test $t, string $code, string $name, array $extra = []) use ($cid, $unit) {
                $u = $unit($extra['unit'] ?? null);
                unset($extra['unit']);

                return $this->ins('test_parameters', $extra + ['company_id' => $cid, 'test_id' => $t->id, 'kind' => 'parameter', 'code' => $code, 'name' => $name, 'result_type' => 'numeric', 'decimals' => 1, 'sort_order' => 1, 'unit_id' => $u]);
            };
            $params = [
                'hb' => $p($hb, 'HB', 'Hemoglobin', ['unit' => 'g/dL']),
                'wbc' => $p($wbc, 'WBC', 'WBC', ['unit' => 'x10^3/uL']),
                'glu' => $p($glu, 'GLU', 'Glucose', ['unit' => 'mg/dL', 'sort_order' => 1]),
                'tc' => $p($lip, 'TC', 'Total Cholesterol', ['unit' => 'mg/dL', 'sort_order' => 1]),
                'hdl' => $p($lip, 'HDL', 'HDL', ['unit' => 'mg/dL', 'sort_order' => 2]),
                'ldl' => $p($lip, 'LDL', 'LDL (calculated)', ['unit' => 'mg/dL', 'sort_order' => 3, 'result_type' => 'formula', 'formula' => '[TC] - [HDL]']),
                'color' => $p($glu, 'COL', 'Colour', ['result_type' => 'text', 'decimals' => null, 'allow_default' => true, 'default_value' => 'Pale yellow', 'sort_order' => 2, 'unit' => null]),
            ];

            $range = fn (string $param, array $r) => $this->ins('reference_ranges', ['company_id' => $cid, 'parameter_id' => $params[$param]] + $r);
            $range('hb', ['sex' => 'male', 'age_min_days' => 4380, 'low' => 13, 'high' => 17, 'critical_low' => 7, 'critical_high' => 20]);
            $range('hb', ['sex' => 'female', 'age_min_days' => 4380, 'low' => 12, 'high' => 15.5, 'critical_low' => 7, 'critical_high' => 20]);
            $range('wbc', ['sex' => 'any', 'age_min_days' => 0, 'low' => 4, 'high' => 10, 'critical_low' => 2, 'critical_high' => 30]);
            $range('glu', ['sex' => 'any', 'age_min_days' => 0, 'low' => 70, 'high' => 100, 'critical_low' => 40, 'critical_high' => 400]);

            $pkg = Package::query()->findOrFail($this->ins('packages', ['company_id' => $cid, 'code' => 'CBCP', 'name' => 'Blood Profile', 'price' => 450]));
            foreach ([$hb, $wbc] as $i => $t) {
                $this->ins('package_items', ['company_id' => $cid, 'package_id' => $pkg->id, 'test_id' => $t->id, 'sort_order' => $i]);
            }

            $list = $this->ins('price_lists', ['company_id' => $cid, 'name' => 'Walk-in', 'is_default' => true]);
            foreach ([[$hb, 300], [$wbc, 250], [$glu, 200], [$lip, 900]] as [$t, $price]) {
                $this->ins('price_list_items', ['company_id' => $cid, 'price_list_id' => $list, 'test_id' => $t->id, 'price' => $price]);
            }
            $this->ins('price_list_items', ['company_id' => $cid, 'price_list_id' => $list, 'package_id' => $pkg->id, 'price' => 450]);

            return compact('hem', 'bio', 'edta', 'serum', 'hb', 'wbc', 'glu', 'lip', 'pkg', 'params') + ['price_list_id' => $list];
        });
    }

    protected function patient(array $lab, array $attrs = []): Patient
    {
        return $this->asSystem(fn () => Patient::factory()->forBranch($lab['branch'])->create($attrs + ['sex' => 'male', 'dob' => now()->subYears(35)->toDateString()]));
    }

    protected function openShift(array $lab, ?User $user = null): void
    {
        $user ??= $lab['reception'];
        $this->inLab($lab, fn () => app(ShiftService::class)->open($user, 0));
    }

    /** Act as a user of the lab inside the request pipeline (same tenant bootstrap as production). */
    protected function as(User $user): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        app(CurrentTenant::class)->setBranchId(null);

        return $this->actingAs($user)->withHeaders(['Accept' => 'application/json']);
    }

    protected function uuid(): string
    {
        return Str::uuid7()->toString();
    }
}
