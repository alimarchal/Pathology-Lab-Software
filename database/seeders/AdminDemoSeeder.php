<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Quality\QcMaterial;
use App\Models\User;
use App\Services\Admin\QcService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Local demo of the back-office: masters, instruments, stock, a purchase order, QC history and 45 days of dashboard statistics. Idempotent; local/testing only. */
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
        $batches = [['SKU-CBC-RGT', 'L2406', 90, 12], ['SKU-GLU-RGT', 'G1190', 20, 6], ['SKU-EDTA', 'E8841', 200, 40], ['SKU-SST', 'S7712', 12, 7], ['SKU-NEEDLE', 'N3301', 400, 3], ['SKU-CTRL-N', 'C220', 10, 1]];
        foreach ($batches as [$sku, $lot, $days, $qty]) {
            $bid = $id();
            DB::table('stock_batches')->insert(['id' => $bid, 'company_id' => $c, 'branch_id' => $branchId, 'item_id' => $itemIds[$sku], 'batch_no' => $lot, 'expiry_date' => now()->addDays($days)->toDateString(),
                'quantity_received' => $qty, 'quantity_on_hand' => $qty, 'unit_cost' => 1500, 'is_quarantined' => false, 'received_at' => $now->copy()->subDays(10), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('stock_movements')->insert(['id' => $id(), 'company_id' => $c, 'batch_id' => $bid, 'movement_type' => 'opening', 'quantity' => $qty, 'unit_cost' => 1500,
                'moved_at' => $now->copy()->subDays(10), 'note' => 'Opening stock', 'user_id' => $owner?->id]);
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
                    $at = now()->subDays(count($zs) - $i)->setTime(8, 30)->toDateTimeString();
                    $vals = [];
                    foreach ($params as $code => $pid) {
                        $vals[] = ['parameter_id' => $pid, 'value' => round($targets[$code][0] + $z * $targets[$code][1], 2)];
                    }
                    app(QcService::class)->record($material, $inst, $vals, $owner, $at);
                }
            });
        }

        // Dashboard statistics (stand-in for what lab:refresh-stats produces from real orders)
        $depts = DB::table('departments')->where('company_id', $c)->orderBy('sort_order')->limit(5)->pluck('id')->all();
        for ($d = 44; $d >= 0; $d--) {
            $date = now()->subDays($d)->toDateString();
            $dow = (int) now()->subDays($d)->dayOfWeek;
            $orders = $dow === 0 ? 14 : 38 + (($d * 7) % 17);
            $net = $orders * (2400 + (($d * 131) % 900));
            DB::table('daily_branch_stats')->insert(['id' => $id(), 'company_id' => $c, 'branch_id' => $branchId, 'stat_date' => $date, 'orders_count' => $orders, 'orders_cancelled' => $d % 6 === 0 ? 2 : 0,
                'patients_registered' => (int) round($orders * 0.4), 'tests_ordered' => $orders * 4, 'reports_released' => $orders - 1, 'critical_results' => $d % 4 === 0 ? 3 : 1, 'invoices_issued' => $orders,
                'gross_amount' => $net * 1.08, 'discount_amount' => $net * 0.08, 'net_amount' => $net, 'collected_amount' => $net * 0.93, 'refunded_amount' => $d % 9 === 0 ? 1500 : 0, 'refreshed_at' => $now]);
            foreach ($depts as $k => $dp) {
                $n = (int) round($orders * 4 / (2 + $k));
                DB::table('daily_department_stats')->insert(['id' => $id(), 'company_id' => $c, 'branch_id' => $branchId, 'department_id' => $dp, 'stat_date' => $date, 'items_ordered' => $n, 'items_resulted' => $n,
                    'items_approved' => $n - 1, 'avg_tat_minutes' => 90 + $k * 55 + (($d * 3) % 25), 'tat_breaches' => $k === 2 && $d % 5 === 0 ? 2 : 0, 'revenue' => $net / (2 + $k) / 2, 'refreshed_at' => $now]);
            }
        }
    }
}
