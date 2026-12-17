<?php

namespace Tests\Feature\MultiBranch;

use App\Services\Access\ApiTokenService;
use App\Services\Access\EffectivePermissions;
use App\Services\DailyStatsRefresher;
use App\Services\PreviousResultLookup;
use App\Support\Access\NavBuilder;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsScenario;
use Tests\TestCase;

/**
 * Owner scenario: one company with 10 branches (own code, numbering prefix and letterhead) and an outsider company with 2 branches.
 * Every role works through its real workflow on its own branch and is then probed for what it must NOT be able to do.
 */
class TenBranchScenarioTest extends TestCase
{
    use BuildsScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScenario();
    }

    private function navKeys($user): array
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user);
        app(PermissionRegistrar::class)->setPermissionsTeamId($user->company_id);
        app(EffectivePermissions::class)->flush();

        return collect(app(NavBuilder::class)->forUser($user)['items'])->pluck('key')->all();
    }

    private function rows(array $json): array
    {
        return BranchIsolationTest::rows($json);
    }

    public function test_the_scenario_is_what_the_owner_asked_for(): void
    {
        $m = $this->sc['main'];
        $this->assertCount(10, $m['branches']);
        $this->assertCount(2, $this->sc['outsider']['branches']);
        $this->assertCount(10, array_unique(array_map(fn ($b) => $b->code, $m['branches'])));
        $this->assertCount(10, array_unique(array_map(fn ($b) => $b->numbering_prefix, $m['branches'])));
        $this->assertSame(10, DB::table('branding_profiles')->where('company_id', $m['company']->id)->whereNotNull('branch_id')->count(), 'own letterhead per branch');
        $this->assertSame(10, count(app(CurrentTenant::class)->accessibleBranchIds($m['users']['owner'])));
        $this->assertSame([$m['branches'][3]->id, $m['branches'][7]->id], collect(app(CurrentTenant::class)->accessibleBranchIds($m['users']['multi']))->sort()->values()->all() === collect([$m['branches'][3]->id, $m['branches'][7]->id])->sort()->values()->all() ? [$m['branches'][3]->id, $m['branches'][7]->id] : []);
        foreach (['lead', 'rec', 'tech', 'path', 'acct', 'store'] as $role) {
            $this->assertCount(10, $m['users'][$role]);
            $this->assertSame([$m['branches'][5]->id], app(CurrentTenant::class)->accessibleBranchIds($m['users'][$role][5]), "{$role}.5 works in branch 5 only");
        }
    }

    public function test_every_role_runs_its_workflow_on_branch_3(): void
    {
        $m = 'main';
        $b3 = $this->scBranch($m, 3);
        $rec = $this->scUser($m, 'rec', 3);

        // receptionist: registers a patient, shift, order, payment, receipt
        $this->as($rec)->postJson('/lab/shifts/open', ['opening_cash' => 100])->assertSuccessful();
        $pid = $this->as($rec)->postJson('/lab/patients', ['name' => 'Scenario Patient Three', 'sex' => 'female', 'dob' => '1990-02-02', 'phone' => '0300-1234567'])->assertCreated()->json('data.id');
        $o = $this->scOrder($m, 3, $pid, ['hb', 'glu'], false);
        $this->assertStringStartsWith('M03-ORD-', $o['order_no'], 'branch 3 prints its own numbering prefix');
        $this->assertStringStartsWith('M03-INV-', $o['invoice_no']);
        $this->as($rec)->postJson("/lab/invoices/{$o['invoice']}/payments", ['method' => 'cash', 'amount' => 300])->assertSuccessful();
        $this->as($rec)->getJson("/lab/orders/{$o['order']}/receipt")->assertOk();
        $this->assertSame('partially_paid', DB::table('invoices')->where('id', $o['invoice'])->value('status'));
        $this->as($rec)->postJson("/lab/invoices/{$o['invoice']}/payments", ['method' => 'cash', 'amount' => 200])->assertSuccessful();
        $this->assertSame('paid', DB::table('invoices')->where('id', $o['invoice'])->value('status'));

        // technician: worklist + samples only, receives the tube and types results
        $tech = $this->scUser($m, 'tech', 3);
        $this->as($tech)->getJson('/lab/worklist')->assertOk();
        $this->as($tech)->getJson('/lab/samples?per_page=50')->assertOk();
        $this->as($tech)->postJson("/lab/samples/{$o['samples'][0]}/receive")->assertSuccessful();
        $lab = $this->scLab($m, 3);
        $items = DB::table('order_items')->where('order_id', $o['order'])->pluck('id', 'test_id');
        $entries = [
            ['order_item_id' => $items[$lab['hb']->id], 'parameter_id' => $lab['params']['hb'], 'value' => '13.1'],
            ['order_item_id' => $items[$lab['glu']->id], 'parameter_id' => $lab['params']['glu'], 'value' => '90'],
        ];
        $this->as($tech)->postJson("/lab/orders/{$o['order']}/results", ['entries' => $entries])->assertOk();
        $this->as($tech)->postJson("/lab/orders/{$o['order']}/results/verify")->assertForbidden();
        $this->as($tech)->getJson("/lab/invoices/{$o['invoice']}")->assertForbidden();
        $this->as($tech)->getJson('/lab/invoices')->assertForbidden();
        $this->as($tech)->getJson('/lab/shifts')->assertForbidden();

        // pathologist: verify, approve, sign (generate the report); cannot type results or take money
        $path = $this->scUser($m, 'path', 3);
        $this->as($path)->postJson("/lab/orders/{$o['order']}/results", ['entries' => $entries])->assertForbidden();
        $this->as($path)->postJson("/lab/orders/{$o['order']}/results/verify")->assertOk();
        $this->as($path)->postJson("/lab/orders/{$o['order']}/results/approve")->assertOk();
        $this->signatureProfile($lab, $path);
        $rep = $this->as($path)->postJson("/orders/{$o['order']}/reports")->assertSuccessful()->json('data.id');
        $this->assertNotNull($rep);
        $pdfText = $this->pdfText($this->as($path)->get("/reports/{$rep}/pdf")->assertOk()->getContent());
        $this->assertStringContainsString("Meridian Diagnostics {$b3->city}", $pdfText, 'report prints the issuing branch letterhead');
        $this->assertStringContainsString('Branch MB03', $pdfText);
        $this->as($path)->postJson("/lab/invoices/{$o['invoice']}/payments", ['method' => 'cash', 'amount' => 1])->assertForbidden();

        // accountant: money screens yes, results/orders creation no
        $acct = $this->scUser($m, 'acct', 3);
        $this->as($acct)->getJson("/lab/invoices/{$o['invoice']}")->assertOk();
        $this->assertContains($o['invoice'], array_column($this->rows($this->as($acct)->getJson('/lab/invoices?per_page=100')->json()), 'id'));
        $this->as($acct)->postJson("/lab/orders/{$o['order']}/results", ['entries' => $entries])->assertForbidden();
        $this->as($acct)->postJson('/lab/orders', ['patient_id' => $pid, 'items' => [['type' => 'test', 'id' => $lab['hb']->id]]])->assertForbidden();

        // store keeper: inventory only, with a purchase order received into branch 3 stock
        $store = $this->scUser($m, 'store', 3);
        $sup = $this->as($store)->postJson('/admin/api/masters/suppliers', ['code' => 'SUP3', 'name' => 'Scenario Supplier'])->assertCreated()->json('data.id');
        $item = $this->as($store)->postJson('/admin/api/masters/items', ['sku' => 'RGT3', 'name' => 'Reagent 3', 'category' => 'reagent', 'uom' => 'box', 'reorder_level' => 5])->assertCreated()->json('data.id');
        $po = $this->as($store)->postJson('/admin/api/inventory/purchase-orders', ['supplier_id' => $sup, 'lines' => [['item_id' => $item, 'qty_ordered' => 10, 'unit_cost' => 100]]])->assertCreated()->json('data.id');
        $this->assertStringStartsWith('M03-PO-', DB::table('purchase_orders')->where('id', $po)->value('po_no'));
        $this->as($store)->postJson("/admin/api/inventory/purchase-orders/{$po}/send")->assertForbidden();   // approval is the branch lead's job
        $this->as($this->scUser($m, 'lead', 3))->postJson("/admin/api/inventory/purchase-orders/{$po}/send")->assertOk();
        $this->as($this->scUser($m, 'lead', 4))->postJson("/admin/api/inventory/purchase-orders/{$po}/send")->assertNotFound();
        $line = DB::table('purchase_order_lines')->where('purchase_order_id', $po)->value('id');
        $this->as($store)->postJson("/admin/api/inventory/purchase-orders/{$po}/receive", ['lines' => [['line_id' => $line, 'qty' => 10, 'batch_no' => 'S3', 'expiry_date' => now()->addYear()->toDateString()]]])->assertCreated();
        $this->assertSame($b3->id, DB::table('stock_batches')->where('item_id', $item)->value('branch_id'));
        $this->as($store)->getJson("/lab/orders/{$o['order']}")->assertForbidden();
        $this->as($store)->getJson("/lab/patients/{$pid}")->assertForbidden();
        $this->as($store)->getJson('/lab/invoices')->assertForbidden();

        // the store keeper of branch 4 cannot see branch 3's PO or stock batch, the owner of the outsider company cannot either
        $this->as($this->scUser($m, 'store', 4))->getJson("/admin/api/inventory/purchase-orders/{$po}")->assertNotFound();
        $this->assertNotContains($po, array_column($this->rows($this->as($this->scUser($m, 'store', 4))->getJson('/admin/api/inventory/purchase-orders?per_page=100')->json()), 'id'));
        $this->as($this->sc['outsider']['users']['owner'])->getJson("/admin/api/inventory/purchase-orders/{$po}")->assertNotFound();
    }

    public function test_menus_direct_urls_tokens_and_searches_are_role_bound(): void
    {
        $m = 'main';
        $nav = fn (string $role, int $i = 5) => $this->navKeys($this->scUser($m, $role, $i));

        $rec = $nav('rec');
        $this->assertContains('orders', $rec);
        $this->assertContains('patients', $rec);
        $this->assertNotContains('inventory', $rec);
        $this->assertNotContains('results', $rec);

        $tech = $nav('tech');
        $this->assertContains('results', $tech);
        $this->assertContains('samples', $tech);
        $this->assertNotContains('billing', $tech);
        $this->assertNotContains('patients', $tech);

        $store = $nav('store');
        $this->assertContains('inventory', $store);
        $this->assertNotContains('orders', $store);
        $this->assertNotContains('billing', $store);
        $this->assertNotContains('results', $store);

        $acct = $nav('acct');
        $this->assertContains('billing', $acct);
        $this->assertNotContains('results', $acct);
        $this->assertNotContains('inventory', $acct);

        $path = $nav('path');
        $this->assertContains('results', $path);
        $this->assertNotContains('billing', $path);

        $owner = $this->navKeys($this->sc[$m]['users']['owner']);
        foreach (['orders', 'patients', 'results', 'billing', 'inventory'] as $k) {
            $this->assertContains($k, $owner);
        }

        // direct URLs: 403 for the screen a role does not have
        $matrix = [
            ['rec', '/admin/api/inventory/stock'], ['rec', '/access/users'], ['rec', '/lab/worklist'], ['rec', '/branding/profiles'],
            ['tech', '/billing'], ['tech', '/lab/invoices'], ['tech', '/lab/patients'], ['tech', '/access/users'], ['tech', '/admin/api/inventory/purchase-orders'],
            ['store', '/orders'], ['store', '/lab/orders'], ['store', '/lab/patients/search?q=abc'], ['store', '/reports/list'], ['store', '/lab/results'],
            ['acct', '/lab/worklist'], ['acct', '/access/branches'], ['acct', '/admin/api/inventory/stock'],
            ['path', '/lab/invoices'], ['path', '/admin/api/inventory/stock'], ['path', '/lab/patients/check-duplicates'],
        ];
        foreach ($matrix as [$role, $url]) {
            $r = $url === '/lab/patients/check-duplicates' ? $this->as($this->scUser($m, $role, 5))->postJson($url, ['name' => 'x', 'sex' => 'male']) : $this->as($this->scUser($m, $role, 5))->getJson($url);
            $this->assertSame(403, $r->getStatusCode(), "{$role} {$url} answered {$r->getStatusCode()}");
        }

        // per-user DENY: receptionist 4 may do everything a receptionist may, except view invoices
        $denied = $this->scUser($m, 'denied');
        $pid = $this->scPatient($m, 4, 'Deny Probe Patient');
        $o = $this->scOrder($m, 4, $pid, ['hb'], false);
        $this->as($denied)->getJson("/lab/orders/{$o['order']}")->assertOk();
        $this->as($denied)->getJson("/lab/invoices/{$o['invoice']}")->assertForbidden();
        $this->as($denied)->getJson('/lab/invoices')->assertForbidden();
        $this->assertNotContains('billing', $this->navKeys($denied));
        $this->as($this->scUser($m, 'rec', 4))->getJson("/lab/invoices/{$o['invoice']}")->assertOk();

        // exports/prints: invoice and receipt of another branch are not printable, labels of another branch's tubes either
        $recA = $this->scUser($m, 'rec', 5);
        $this->as($recA)->get("/print/invoices/{$o['invoice']}")->assertNotFound();
        $this->as($recA)->get("/print/receipt?invoice_id={$o['invoice']}")->assertNotFound();
        $this->as($this->scUser($m, 'rec', 4))->get("/print/invoices/{$o['invoice']}")->assertOk();

        // search endpoints: scoped by role permission, and by company
        $this->as($this->scUser($m, 'rec', 5))->getJson('/lab/patients/search?q=Deny')->assertOk();
        $osearch = $this->as($this->sc['outsider']['users']['owner'])->getJson('/lab/patients/search?q=Deny');
        $this->assertSame([], $this->rows($osearch->json()));
        $this->as($this->sc['outsider']['users']['owner'])->getJson("/lab/samples/barcode/{$o['barcodes'][0]}")->assertNotFound();

        // API tokens: abilities are the role's permissions and the branch header is limited to the user's branches
        $svc = app(ApiTokenService::class);
        $mk = function ($u) use ($svc) {
            $this->app['auth']->forgetGuards();
            app(EffectivePermissions::class)->flush();

            return $svc->issue($u, 'sc')['token'];
        };
        $tok = $mk($this->scUser($m, 'tech', 5));
        $this->flushHeaders()->withToken($tok)->getJson('/api/v1/access')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['X-Branch-Id' => $this->scBranch($m, 6)->id])->getJson('/api/v1/me')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['X-Branch-Id' => $this->scBranch($m, 5)->id])->getJson('/api/v1/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['X-Branch-Id' => $this->sc['outsider']['branches'][1]->id])->getJson('/api/v1/me')->assertForbidden();
        $this->flushHeaders();
        $this->as($this->scUser($m, 'rec', 5));
    }

    public function test_owner_sees_and_switches_all_ten_branches_but_a_branch_lead_is_tied_to_one(): void
    {
        $m = 'main';
        $owner = $this->sc[$m]['users']['owner'];
        $orders = [];
        foreach ([1, 4, 9, 10] as $i) {
            $orders[$i] = $this->scOrder($m, $i, $this->scPatient($m, $i, "Probe {$i}"), ['hb'], true);
        }

        $this->as($owner);
        $this->getJson('/dashboard')->assertOk();
        $this->assertCount(10, $this->rows($this->getJson('/access/branches')->assertOk()->json()));

        foreach ($orders as $i => $o) {
            $this->postJson('/branch/switch', ['branch_id' => $this->scBranch($m, $i)->id])->assertRedirect();
            $ids = array_column($this->rows($this->getJson('/lab/orders?per_page=100')->json()), 'id');
            $this->assertContains($o['order'], $ids, "owner in branch {$i} sees its order");
            $this->assertCount(1, $ids, "and only that branch's order");
        }
        $this->postJson('/branch/switch', ['branch_id' => null])->assertRedirect();
        $this->assertCount(4, $this->rows($this->getJson('/lab/orders?per_page=100')->json()));

        // outsider company never appears for the owner, the owner never appears for the outsider
        $osOrder = $this->scOrder('outsider', 1, $this->scPatient('outsider', 1, 'Outsider Patient'), ['hb'], true);
        $this->as($owner)->postJson('/branch/switch', ['branch_id' => null]);
        $this->assertNotContains($osOrder['order'], array_column($this->rows($this->getJson('/lab/orders?per_page=100')->json()), 'id'));
        $this->as($this->sc['outsider']['users']['owner'])->postJson('/branch/switch', ['branch_id' => null]);
        $this->assertSame([$osOrder['order']], array_column($this->rows($this->getJson('/lab/orders?per_page=100')->json()), 'id'));
        $this->postJson('/branch/switch', ['branch_id' => $this->scBranch($m, 1)->id])->assertStatus(422);

        // branch lead 9: own branch only, cannot switch, cannot open another branch's documents
        $lead = $this->scUser($m, 'lead', 9);
        $this->as($lead)->postJson('/branch/switch', ['branch_id' => $this->scBranch($m, 10)->id])->assertStatus(422);
        $this->as($lead)->postJson('/branch/switch', ['branch_id' => null])->assertStatus(422);
        $ids = array_column($this->rows($this->as($lead)->getJson('/lab/orders?per_page=100')->json()), 'id');
        $this->assertSame([$orders[9]['order']], $ids);
        $this->as($lead)->getJson("/lab/orders/{$orders[10]['order']}")->assertNotFound();
        $this->as($lead)->getJson("/lab/invoices/{$orders[4]['invoice']}")->assertNotFound();
        $this->as($lead)->getJson('/lab/invoices?per_page=100')->assertOk();
        $this->assertSame([$orders[9]['invoice']], array_column($this->rows($this->getJson('/lab/invoices?per_page=100')->json()), 'id'));

        // the two-branch receptionist works in 3 and 7 only
        $multi = $this->scUser($m, 'multi');
        $o3 = $this->scOrder($m, 3, $this->scPatient($m, 3, 'Probe 3'), ['hb'], false);
        $o7 = $this->scOrder($m, 7, $this->scPatient($m, 7, 'Probe 7'), ['hb'], false);
        $this->as($multi)->postJson('/branch/switch', ['branch_id' => $this->scBranch($m, 7)->id])->assertRedirect();
        $this->assertSame([$o7['order']], array_column($this->rows($this->getJson('/lab/orders?per_page=100')->json()), 'id'));
        $this->postJson('/branch/switch', ['branch_id' => $this->scBranch($m, 3)->id])->assertRedirect();
        $this->assertSame([$o3['order']], array_column($this->rows($this->getJson('/lab/orders?per_page=100')->json()), 'id'));
        $this->postJson('/branch/switch', ['branch_id' => $this->scBranch($m, 5)->id])->assertStatus(422);
    }

    public function test_company_cross_branch_flows_numbering_dashboards_close_and_referral(): void
    {
        $m = 'main';
        $pid = $this->scPatient($m, 3, 'Traveller Patient');

        // same patient: branch 3 first, branch 7 later, previous result visible from branch 7 (company-level patient)
        $o3 = $this->scOrder($m, 3, $pid, ['hb'], true);
        $lab3 = $this->scLab($m, 3);
        $item3 = DB::table('order_items')->where('order_id', $o3['order'])->value('id');
        $this->as($this->scUser($m, 'tech', 3))->postJson("/lab/orders/{$o3['order']}/results", ['entries' => [['order_item_id' => $item3, 'parameter_id' => $lab3['params']['hb'], 'value' => '13.3']]])->assertOk();
        $this->as($this->scUser($m, 'path', 3))->postJson("/lab/orders/{$o3['order']}/results/verify")->assertOk();
        $this->as($this->scUser($m, 'path', 3))->postJson("/lab/orders/{$o3['order']}/results/approve")->assertOk();

        $o7 = $this->scOrder($m, 7, $pid, ['hb'], true);
        $this->assertSame(1, DB::table('patients')->where('company_id', $this->sc[$m]['company']->id)->where('name', 'Traveller Patient')->count());
        $this->assertStringStartsWith('M07-ORD-', $o7['order_no']);
        $this->assertStringStartsWith('M03-ORD-', $o3['order_no']);
        $lab7 = $this->scLab($m, 7);
        $item7 = DB::table('order_items')->where('order_id', $o7['order'])->value('id');
        $prev = app(PreviousResultLookup::class);
        $found = app(CurrentTenant::class)->runAs($this->sc[$m]['company']->id, $this->scBranch($m, 7)->id, fn () => $prev->forPatient($pid, [$lab7['params']['hb']], $o7['order']));
        $this->assertSame('13.3', rtrim(rtrim((string) $found[$lab7['params']['hb']]->value_numeric, '0'), '.'), 'branch 7 sees the value approved in branch 3');
        $sheet = $this->as($this->scUser($m, 'tech', 7))->getJson("/lab/orders/{$o7['order']}/results")->assertOk();
        $this->assertStringContainsString('13.3', json_encode($sheet->json()), 'result sheet at branch 7 shows the branch-3 previous value');
        $this->as($this->sc['outsider']['users']['owner'])->getJson("/lab/patients/{$pid}")->assertNotFound();

        // gapless per-branch numbering in all 10 branches: three orders each, series 1..3 inside every branch
        $per = [];
        foreach (range(1, 10) as $i) {
            $p = $this->scPatient($m, $i, "Series Patient {$i}");
            foreach (range(1, 3) as $_) {
                $per[$i][] = $this->scOrder($m, $i, $p, ['hb'], false)['order_no'];
            }
        }
        foreach ($per as $i => $nos) {
            $prefix = sprintf('M%02d-ORD-26-', $i);
            $start = in_array($i, [3, 7], true) ? 2 : 1;   // branches 3 and 7 already issued one order above
            $this->assertSame(array_map(fn ($n) => $prefix.str_pad((string) $n, 6, '0', STR_PAD_LEFT), range($start, $start + 2)), $nos, "branch {$i} numbering");
        }

        // dashboards add up: sum of the branch summary rows = company total; one branch's dashboard is its own
        app(DailyStatsRefresher::class)->refresh($this->sc[$m]['company']->id, CarbonImmutable::today()->subDay(), CarbonImmutable::today()->addDay());
        $total = (int) DB::table('orders')->where('company_id', $this->sc[$m]['company']->id)->count();
        $this->assertSame($total, (int) DB::table('daily_branch_stats')->where('company_id', $this->sc[$m]['company']->id)->sum('orders_count'));
        $this->assertSame(10, DB::table('daily_branch_stats')->where('company_id', $this->sc[$m]['company']->id)->distinct()->count('branch_id'));
        $this->assertSame($total, (int) $this->as($this->sc[$m]['users']['owner'])->getJson('/admin/api/dashboard')->assertOk()->json('sections.activity.orders.value'));
        $one = $this->as($this->scUser($m, 'lead', 5))->getJson('/admin/api/dashboard')->assertOk();
        $this->assertSame(3, (int) $one->json('sections.activity.orders.value'));
        $this->assertSame($this->scBranch($m, 5)->id, $one->json('branch_id'));

        // closing a branch: its staff are locked out of everything, other branches and history untouched; main branch cannot close
        $this->as($this->scUser($m, 'rec', 8))->postJson('/lab/shifts/'.DB::table('cashier_shifts')->where('branch_id', $this->scBranch($m, 8)->id)->value('id').'/close', ['counted_cash' => 0])->assertSuccessful();
        $this->as($this->sc[$m]['users']['owner'])->postJson("/access/branches/{$this->scBranch($m, 8)->id}/close")->assertOk();
        $this->assertSame([], $this->rows($this->as($this->scUser($m, 'rec', 8))->getJson('/lab/orders?per_page=100')->json()));
        $this->as($this->scUser($m, 'tech', 8))->getJson('/lab/samples')->assertOk();
        $this->assertSame([], $this->rows($this->getJson('/lab/samples?per_page=100')->json()));
        $this->as($this->sc[$m]['users']['owner'])->postJson("/access/branches/{$this->scBranch($m, 1)->id}/close")->assertStatus(422);
        $this->assertSame(3, count($this->rows($this->as($this->scUser($m, 'rec', 9))->getJson('/lab/orders?per_page=100')->json())));
        $this->assertSame(10, DB::table('branches')->where('company_id', $this->sc[$m]['company']->id)->count(), 'closing keeps the branch row and its history');
        $this->assertSame(3, DB::table('orders')->where('branch_id', $this->scBranch($m, 8)->id)->count());
    }
}
