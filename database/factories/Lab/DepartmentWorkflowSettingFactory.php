<?php

namespace Database\Factories\Lab;

use App\Models\Company;
use App\Models\Lab\Department;
use App\Models\Lab\DepartmentWorkflowSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DepartmentWorkflowSetting> */
class DepartmentWorkflowSettingFactory extends Factory
{
    protected $model = DepartmentWorkflowSetting::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'department_id' => fn (array $a) => Department::factory()->state(['company_id' => $a['company_id']]),
        ];
    }
}
