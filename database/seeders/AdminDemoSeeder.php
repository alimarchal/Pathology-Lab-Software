<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Quality\QcMaterial;
use App\Models\User;
use App\Services\Admin\QcService;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\Demo\DemoClock;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Local demo of the back-office: masters, stock items, instruments and QC history (stock itself, purchasing and the day-to-day work come from DemoActivitySeeder). Idempotent; local/testing only. */
class AdminDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('AdminDemoSeeder runs only in the local or testing environment.');
        }
        $tenant = app(CurrentTenant::class);
        $company = $tenant->withoutTenancy(fn () => Company::query()->where('slug', 'demo-lab')->first());
        if ($company === null) {
            return;
        }
        $branchId = (string) DB::table('branches')->where('company_id', $company->id)->orderBy('created_at')->value('id');
        $owner = $tenant->withoutTenancy(fn () => User::query()->where('company_id', $company->id)->orderBy('created_at')->first());
        DB::transaction(fn () => $this->seedCompany((string) $company->id, $branchId, $owner));
    }

    public function seedCompany(string $c, string $branchId, ?User $owner = null): void
    {
        if (DB::table('referrers')->where('company_id', $c)->exists()) {
            return;
        }
        $now = now();
        $id = fn () => (string) Str::uuid7();
        $ins = function (string $table, array $rows) use ($c, $now, $id) {
            foreach ($rows as $r) {
                DB::table($table)->insert($r + ['id' => $id(), 'company_id' => $c, 'created_at' => $now, 'updated_at' => $now]);
            }
        };

        $ins('referrers', [
            ['code' => 'DR001', 'name' => 'Dr. Ayesha Khan', 'kind' => 'doctor', 'specialization' => 'Physician', 'phone' => '0300-1112233'],
            ['code' => 'DR002', 'name' => 'Dr. Imran Siddiqui', 'kind' => 'doctor', 'specialization' => 'Cardiologist', 'phone' => '0321-4445566'],
            ['code' => 'HOS01', 'name' => 'City Care Hospital', 'kind' => 'hospital', 'phone' => '042-3555000'],
            ['code' => 'CLN01', 'name' => 'Noor Family Clinic', 'kind' => 'clinic', 'phone' => '042-3777000'],
        ]);
        $ins('collection_centres', [
            ['branch_id' => $branchId, 'code' => 'CC01', 'name' => 'Gulberg Collection Point', 'city' => 'Lahore', 'phone' => '042-3111222'],
            ['branch_id' => $branchId, 'code' => 'CC02', 'name' => 'Model Town Collection Point', 'city' => 'Lahore'],
        ]);
        $ins('corporate_clients', [
            ['code' => 'CORP01', 'name' => 'Bright Textiles Ltd', 'contact_person' => 'HR Office', 'payment_terms_days' => 30],
            ['code' => 'CORP02', 'name' => 'Green Valley School', 'contact_person' => 'Accounts', 'payment_terms_days' => 15],
        ]);
        $ins('rejection_reasons', [
            ['code' => 'HEMOLYSED', 'name' => 'Haemolysed sample', 'requires_recollection' => true],
            ['code' => 'CLOTTED', 'name' => 'Clotted sample', 'requires_recollection' => true],
            ['code' => 'QNS', 'name' => 'Quantity not sufficient', 'requires_recollection' => true],
            ['code' => 'WRONGTUBE', 'name' => 'Wrong container', 'requires_recollection' => true],
            ['code' => 'UNLABELLED', 'name' => 'Unlabelled sample', 'requires_recollection' => false],
        ]);
        $ins('suppliers', [
            ['code' => 'SUP01', 'name' => 'MedLine Diagnostics', 'contact_person' => 'Sales desk', 'phone' => '042-3999000', 'payment_terms_days' => 30],
            ['code' => 'SUP02', 'name' => 'Pak Lab Supplies', 'contact_person' => 'Bilal', 'phone' => '0333-9998877', 'payment_terms_days' => 15],
        ]);
        $sup = DB::table('suppliers')->where('company_id', $c)->orderBy('code')->pluck('id')->all();

        $items = [
            ['SKU-CBC-RGT', 'CBC reagent pack', 'reagent', 'pack', 5, 10, $sup[0]], ['SKU-GLU-RGT', 'Glucose reagent 500 ml', 'reagent', 'bottle', 4, 8, $sup[0]],
            ['SKU-EDTA', 'EDTA tubes (purple)', 'consumable', 'box', 10, 30, $sup[1]], ['SKU-SST', 'Gel/serum tubes (yellow)', 'consumable', 'box', 10, 30, $sup[1]],
            ['SKU-NEEDLE', 'Vacutainer needles 21G', 'consumable', 'box', 8, 20, $sup[1]], ['SKU-SLIDES', 'Glass slides', 'consumable', 'box', 3, 10, $sup[1]],
            ['SKU-CTRL-N', 'QC control normal', 'control', 'vial', 2, 6, $sup[0]],
        ];
        $itemIds = [];
        foreach ($items as [$sku, $name, $cat, $uom, $re, $rq, $s]) {
            $itemIds[$sku] = $id();
            DB::table('items')->insert(['id' => $itemIds[$sku], 'company_id' => $c, 'sku' => $sku, 'name' => $name, 'category' => $cat, 'uom' => $uom, 'reorder_level' => $re, 'reorder_qty' => $rq,
                'track_expiry' => true, 'standard_cost' => 1500, 'preferred_supplier_id' => $s, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $dept = DB::table('departments')->where('company_id', $c)->orderBy('sort_order')->limit(1)->value('id');
        $ins('instruments', [
            ['branch_id' => $branchId, 'department_id' => $dept, 'code' => 'HEM01', 'name' => 'Sysmex XN-550', 'manufacturer' => 'Sysmex', 'model' => 'XN-550', 'status' => 'active', 'interface_type' => 'astm', 'is_active' => true, 'calibration_due_on' => now()->addDays(20)->toDateString()],
            ['branch_id' => $branchId, 'department_id' => $dept, 'code' => 'CHM01', 'name' => 'Mindray BS-240', 'manufacturer' => 'Mindray', 'model' => 'BS-240', 'status' => 'active', 'interface_type' => 'astm', 'is_active' => true, 'calibration_due_on' => now()->addDays(120)->toDateString()],
        ]);

        // QC: one control with two parameters and 24 days of runs, ending with a Westgard warning
        $mat = $id();
        DB::table('qc_materials')->insert(['id' => $mat, 'company_id' => $c, 'name' => 'Bio-Rad Normal', 'manufacturer' => 'Bio-Rad', 'lot_no' => 'LOT-2406', 'level' => 1, 'expiry_date' => now()->addMonths(8)->toDateString(), 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $params = DB::table('test_parameters as tp')->join('tests as t', 't.id', '=', 'tp.test_id')->where('tp.company_id', $c)->where('tp.result_type', 'numeric')->whereIn('tp.code', ['FBS', 'RBS'])->pluck('tp.id', 'tp.code')->all();
        $inst = DB::table('instruments')->where('company_id', $c)->where('code', 'CHM01')->value('id');
        $targets = ['FBS' => [90.0, 3.0], 'RBS' => [150.0, 5.0]];
        foreach ($params as $code => $pid) {
            DB::table('qc_targets')->insert(['id' => $id(), 'company_id' => $c, 'material_id' => $mat, 'parameter_id' => $pid, 'instrument_id' => $inst, 'mean' => $targets[$code][0], 'sd' => $targets[$code][1], 'created_at' => $now, 'updated_at' => $now]);
        }
        if ($owner !== null && $params !== []) {
            app(CurrentTenant::class)->runAs($c, $branchId, function () use ($mat, $inst, $params, $targets, $owner) {
                $material = QcMaterial::query()->findOrFail($mat);
                $zs = [0.2, -0.5, 0.8, -0.3, 0.1, 0.9, -0.7, 0.4, -0.2, 1.1, 0.3, -0.6, 0.5, -0.1, 0.7, -0.9, 0.2, 0.6, -0.4, 0.0, 1.3, 1.6, 2.2, 2.4];
                foreach ($zs as $i => $z) {
                    $time = now()->subDays(count($zs) - $i)->setTime(3, 30); // 08:30 in Lahore
                    $vals = [];
                    foreach ($params as $code => $pid) {
                        $vals[] = ['parameter_id' => $pid, 'value' => round($targets[$code][0] + $z * $targets[$code][1], 2)];
                    }
                    DemoClock::run(function () use ($material, $inst, $vals, $owner, $time) {
                        DemoClock::at($time);
                        app(QcService::class)->record($material, $inst, $vals, $owner, $time->toDateTimeString());
                    });
                }
            });
        }
    }
}
