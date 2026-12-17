<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Party\Patient;
use App\Models\Rbac\Role;
use App\Models\User;
use App\Notifications\CriticalResultNeedsCall;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Two companies (A, B) x two branches each (1, 2), real data in every branch built through the real services/endpoints.
 *
 * $this->w['A'] = [
 *   company, owner, br[1|2] (Branch), lab[1|2] (fixture arrays accepted by the Builds* helpers),
 *   rec[1|2] (Receptionist limited to that branch), tech[1|2], path[1|2], multi (Receptionist on BOTH branches, no view_all),
 *   mgr (Branch Manager: branches.view_all), nobranch (Receptionist with no branch row at all),
 *   patient (company-level, registered at branch 1), d[1|2] (ids of the branch's data)
 * ]
 */
trait BuildsMultiBranchWorld
{
    use BuildsLabFixtures, BuildsReportFixtures;

    /** @var array<string, array<string, mixed>> */
    protected array $w = [];

    protected function buildWorld(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        // private per-process disks: Storage::fake() uses one shared folder, which parallel test runs would wipe under each other
        $root = sys_get_temp_dir().'/mb-disks-'.getmypid();
        foreach (['phi', 'private', 'public_assets'] as $disk) {
            config(["filesystems.disks.{$disk}" => ['driver' => 'local', 'root' => "{$root}/{$disk}", 'throw' => true]]);
            Storage::purge($disk);
        }
        register_shutdown_function(fn () => is_dir($root) && exec('rm -rf '.escapeshellarg($root)));

        foreach (['A', 'B'] as $k) {
            $this->w[$k] = $this->buildCompany($k);
        }
    }

    /** @return array<string, mixed> */
    private function buildCompany(string $k): array
    {
        $base = $this->createLab("Company {$k}");
        $cat = $this->catalog($base);
        $company = $base['company'];

        $b2 = $this->asSystem(function () use ($company, $k) {
            $branch = (new Branch)->forceFill([
                'company_id' => $company->id, 'code' => "{$k}2", 'name' => "Company {$k} Branch 2", 'is_main' => false, 'numbering_prefix' => "{$k}2",
                'phone' => "042-2{$k}2222", 'address' => "{$k}2 Second Street",
            ]);
            $branch->save();

            return $branch;
        });
        $this->asSystem(fn () => $base['owner']->grantBranches([$b2->id]));

        $w = ['company' => $company, 'owner' => $base['owner'], 'cat' => $cat, 'br' => [1 => $base['branch'], 2 => $b2]];

        foreach ([1, 2] as $i) {
            $w['lab'][$i] = ['company' => $company, 'branch' => $w['br'][$i], 'owner' => $base['owner']] + $cat;
            $w['rec'][$i] = $this->staff($w['lab'][$i], 'Receptionist', $w['br'][$i]);
            $w['tech'][$i] = $this->staff($w['lab'][$i], 'Technician', $w['br'][$i]);
            $w['path'][$i] = $this->staff($w['lab'][$i], 'Pathologist', $w['br'][$i]);
        }

        // everything except the company-wide switches: the strongest user who is still tied to ONE branch
        $role = $this->asSystem(function () use ($company) {
            $reg = app(PermissionRegistrar::class);
            $reg->setPermissionsTeamId($company->id);
            $r = Role::findOrCreate('Branch Admin', PermissionCatalog::GUARD);
            $r->syncPermissions(array_values(array_diff(PermissionCatalog::all(), ['branches.view_all', 'branches.manage', 'roles.manage'])));
            $reg->setPermissionsTeamId(null);

            return $r;
        });
        foreach ([1, 2] as $i) {
            $w['lim'][$i] = $this->staff($w['lab'][$i], 'Branch Admin', $w['br'][$i]);
        }

        $w['multi'] = $this->staff($w['lab'][1], 'Receptionist', $w['br'][1]);
        $this->asSystem(fn () => $w['multi']->grantBranches([$b2->id]));
        $w['mgr'] = $this->staff($w['lab'][1], 'Branch Manager', $w['br'][1]);
        $w['nobranch'] = $this->staff($w['lab'][1], 'Receptionist');
        $this->asSystem(function () use ($w) {
            DB::table('branch_user')->where('user_id', $w['nobranch']->id)->delete();
            DB::table('users')->where('id', $w['nobranch']->id)->update(['default_branch_id' => null]);
        });
        $w['nobranch']->refresh();

        $w['patient'] = $this->patient($w['lab'][1], ['name' => $k === 'A' ? 'Aaliyah Zorrin' : 'Bashir Quillon']);

        foreach ([1, 2] as $i) {
            $w['d'][$i] = $this->branchData($w, $i, $k);
        }

        // company-level ids (never visible to the other company)
        $w['c'] = $this->asSystem(fn () => [
            'patient' => [$w['patient']->id],
            'test' => [$cat['hb']->id, $cat['glu']->id], 'package' => [$cat['pkg']->id], 'list' => [$cat['price_list_id']],
            'branch' => [$w['br'][1]->id, $w['br'][2]->id],
            'user' => DB::table('users')->where('company_id', $company->id)->pluck('id')->all(),
            'role' => DB::table('roles')->where('company_id', $company->id)->pluck('id')->all(),
            'brandingProfile' => DB::table('branding_profiles')->where('company_id', $company->id)->pluck('id')->all(),
            'department' => [$cat['hem']->id, $cat['bio']->id],
        ]);

        return $w;
    }

    /** @return array<string, mixed> */
    private function branchData(array $w, int $i, string $k): array
    {
        $lab = $w['lab'][$i];
        $cid = $w['company']->id;
        $bid = $w['br'][$i]->id;
        $rec = $w['rec'][$i];
        $d = [];

        $this->app['auth']->forgetGuards();
        $this->openShift($lab, $rec);
        $r = $this->as($rec)->postJson('/lab/orders', [
            'patient_id' => $w['patient']->id, 'collect_now' => true,
            'items' => [['type' => 'test', 'id' => $lab['hb']->id], ['type' => 'test', 'id' => $lab['glu']->id]],
            'payments' => [['method' => 'cash', 'amount' => 200]],
        ]);
        $r->assertCreated();
        $o = $r->json('data');
        $d['order'] = $o['order']['id'];
        $d['order_no'] = $o['order']['order_no'];
        $d['invoice'] = $o['invoice']['id'];
        $d['invoice_no'] = $o['invoice']['invoice_no'];
        $d['samples'] = array_column($o['samples'], 'id');
        $d['barcodes'] = array_column($o['samples'], 'barcode');
        $d['payments'] = $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $d['invoice'])->pluck('id')->all());
        $d['shift'] = $this->asSystem(fn () => DB::table('cashier_shifts')->where('branch_id', $bid)->value('id'));
        $d['order_items'] = $this->asSystem(fn () => DB::table('order_items')->where('order_id', $d['order'])->pluck('id')->all());

        // an approved + finalized report in this branch (own order, results, report)
        $this->app['auth']->forgetGuards();
        $this->signatureProfile($lab, $w['owner']);
        $fr = $this->finalReport($lab);
        $d['report'] = $fr['report']->id;
        $d['report_order'] = $fr['order']->id;
        $d['result'] = $this->asSystem(fn () => DB::table('results')->join('order_items', 'order_items.id', '=', 'results.order_item_id')->where('order_items.order_id', $fr['order']->id)->value('results.id'));
        $d['report_item'] = $this->asSystem(fn () => DB::table('order_items')->where('order_id', $fr['order']->id)->value('id'));

        // QC, stock, purchase order, instrument, coupon
        $mat = $this->asSystem(fn () => $this->ins('qc_materials', ['company_id' => $cid, 'name' => "QC {$k}{$i}", 'lot_no' => "LOT{$k}{$i}", 'level' => 1]));
        $d['qc_run'] = $this->asSystem(fn () => $this->ins('qc_runs', ['company_id' => $cid, 'branch_id' => $bid, 'material_id' => $mat, 'performed_by' => $w['tech'][$i]->id]));
        $d['qc_material'] = $mat;
        $item = $this->asSystem(fn () => $this->ins('items', ['company_id' => $cid, 'sku' => "SKU-{$k}{$i}", 'name' => "Reagent {$k}{$i}"]));
        $d['batch'] = $this->asSystem(fn () => $this->ins('stock_batches', ['company_id' => $cid, 'branch_id' => $bid, 'item_id' => $item, 'batch_no' => "B{$k}{$i}", 'quantity_received' => 10, 'quantity_on_hand' => 10, 'expiry_date' => now()->addYear()->toDateString()]));
        $d['item'] = $item;
        $d['movement'] = $this->asSystem(fn () => $this->ins('stock_movements', ['company_id' => $cid, 'batch_id' => $d['batch'], 'movement_type' => 'receipt', 'quantity' => 10]));
        $sup = $this->asSystem(fn () => $this->ins('suppliers', ['company_id' => $cid, 'code' => "SUP{$k}{$i}", 'name' => "Supplier {$k}{$i}"]));
        $d['po'] = $this->asSystem(fn () => $this->ins('purchase_orders', ['company_id' => $cid, 'branch_id' => $bid, 'po_no' => "PO-{$k}{$i}-1", 'supplier_id' => $sup]));
        $d['instrument'] = $this->asSystem(fn () => $this->ins('instruments', ['company_id' => $cid, 'branch_id' => $bid, 'code' => "INS{$k}{$i}", 'name' => "Analyzer {$k}{$i}", 'interface_type' => 'astm']));
        $d['coupon'] = $this->asSystem(fn () => $this->ins('coupons', ['company_id' => $cid, 'branch_id' => $bid, 'code' => "CPN{$k}{$i}", 'name' => "Coupon {$k}{$i}", 'kind' => 'percent', 'value' => 10]));

        $this->app['auth']->forgetGuards();

        // a stored notification for the branch's receptionist, and an attachment on the branch's order
        $w['rec'][$i]->notifyNow(new CriticalResultNeedsCall(Str::uuid7()->toString(), Str::uuid7()->toString(), "Potassium {$k}{$i}"));
        $d['notification'] = $this->asSystem(fn () => DB::table('notifications')->where('notifiable_id', $w['rec'][$i]->id)->value('id'));

        $png = $this->png();
        $up = $this->as($rec)->postJson('/attachments', ['kind' => 'order_file', 'file' => UploadedFile::fake()->createWithContent("scan{$k}{$i}.png", $png), 'attachable_type' => 'order', 'attachable_id' => $d['order']]);
        $up->assertCreated();
        $d['attachment'] = $up->json('data.id');

        return $d;
    }

    protected function png(): string
    {
        $im = imagecreatetruecolor(64, 48);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 120, 200));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /** Every id a user of company $k working in branch $i must NOT see: all of the other company, plus the other branch's branch-level rows. */
    protected function foreignIds(string $k, int $branch): array
    {
        $other = $k === 'A' ? 'B' : 'A';
        $ids = [];

        foreach ([1, 2] as $i) {
            foreach ($this->w[$other]['d'][$i] as $key => $v) {
                foreach ((array) $v as $x) {
                    if (is_string($x) && Str::isUuid($x)) {
                        $ids[$x] = "{$other}{$i}.{$key}";
                    }
                }
            }
        }

        $o = $branch === 1 ? 2 : 1;
        foreach ($this->w[$k]['d'][$o] as $key => $v) {
            if (in_array($key, ['item', 'qc_material'], true)) {
                continue; // company-level masters (reagent catalogue, QC lots) are shared by all branches of a company
            }

            foreach ((array) $v as $x) {
                if (is_string($x) && Str::isUuid($x)) {
                    $ids[$x] = "{$k}{$o}.{$key}";
                }
            }
        }

        return $ids;
    }

    protected function cleanWorld(): void
    {
        $this->w = [];
    }

    protected function company(string $k): Company
    {
        return $this->w[$k]['company'];
    }

    protected function brUser(string $k, string $role, int $i): User
    {
        return $this->w[$k][$role][$i];
    }

    protected function patientOf(string $k): Patient
    {
        return $this->w[$k]['patient'];
    }
}
