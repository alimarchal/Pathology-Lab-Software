<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Services\Analyzer\MachineSeeder;
use App\Services\Analyzer\ProfileService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;

/** Generic analyzer-family profiles for every company (create-if-missing; edits and deletions are never undone). */
class AnalyzerProfileSeeder extends Seeder
{
    public function run(): void
    {
        app(MachineSeeder::class)->seed(); // the shared machine library (analyzers common in Pakistani labs)
        $service = app(ProfileService::class);
        foreach (app(CurrentTenant::class)->withoutTenancy(fn () => Company::query()->pluck('id')->all()) as $id) {
            $service->seedCompany((string) $id);
        }
    }
}
