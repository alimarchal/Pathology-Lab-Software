<?php

namespace Tests\Feature\Admin;

use App\Services\Admin\DashboardService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class BackOfficeTest extends AdminTestCase
{
    // ---- masters --------------------------------------------------------------------------------------------------------------

    public function test_master_crud_filters_and_in_use_protection(): void
    {
        $o = $this->owner();
        $r = $this->as($o)->postJson($this->api('masters/referrers'), ['code' => 'dr9', 'name' => 'Dr. Nine', 'kind' => 'doctor'])->assertCreated();
        $id = $r->json('data.id');
        $this->assertSame('DR9', DB::table('referrers')->where('id', $id)->value('code'));
        $this->as($o)->postJson($this->api('masters/referrers'), ['code' => 'DR9', 'name' => 'Dup', 'kind' => 'doctor'])->assertStatus(422)->assertJsonValidationErrors('code');
        $rr = $this->as($o)->patchJson($this->api("masters/referrers/{$id}"), ['name' => 'Dr. Nine Updated']);
        $this->assertSame(200, $rr->status(), $rr->getContent());
        $this->assertSame(1, $this->as($o)->getJson($this->api('masters/referrers?filter[search]=updated'))->json('total'));
        $this->as($o)->getJson($this->api('masters/referrers?filter[nope]=1'))->assertStatus(400);

        $unit = DB::table('units')->where('company_id', $this->lab['company']->id)->value('id');
        $this->as($o)->deleteJson($this->api("masters/units/{$unit}"))->assertStatus(409)->assertJsonPath('reason', 'in_use');
        $this->as($o)->deleteJson($this->api("masters/referrers/{$id}"))->assertOk();
    }

    public function test_masters_are_permission_gated(): void
    {
        $this->as($this->lab['reception'])->postJson($this->api('masters/units'), ['code' => 'XX', 'name' => 'xx'])->assertForbidden();
        $this->as($this->lab['tech'])->getJson($this->api('inventory/purchase-orders'))->assertForbidden();
        $this->as($this->lab['reception'])->getJson($this->api('instruments'))->assertForbidden();
        $this->as($this->lab['reception'])->getJson($this->api('qc/summary'))->assertForbidden();
    }

    public function test_commission_rules_are_replaced_as_a_set_and_validated(): void
    {
        $o = $this->owner();
        $ref = $this->as($o)->postJson($this->api('masters/referrers'), ['code' => 'DR1', 'name' => 'Dr One', 'kind' => 'doctor'])->json('data.id');
        $this->as($o)->putJson($this->api("referrers/{$ref}/rules"), ['rules' => [['scope' => 'all', 'rate_type' => 'percent', 'rate' => 120, 'basis' => 'net']]])->assertStatus(422)->assertJsonValidationErrors('rules.0.rate');
        $this->as($o)->putJson($this->api("referrers/{$ref}/rules"), ['rules' => [['scope' => 'department', 'department_id' => $this->lab['hem']->id, 'rate_type' => 'percent', 'rate' => 10, 'basis' => 'net']]])->assertOk();
        $this->as($o)->putJson($this->api("referrers/{$ref}/rules"), ['rules' => []])->assertOk();
        $this->assertSame(0, $this->as($o)->getJson($this->api("referrers/{$ref}/rules"))->json('data.rules') ? 1 : 0);
    }

    public function test_cross_company_isolation_everywhere(): void
    {
        $other = $this->createLab('Other Lab');
        $this->asSystem(fn () => DB::table('referrers')->insert(['id' => $this->uuid(), 'company_id' => $other['company']->id, 'code' => 'ZZ', 'name' => 'Secret Dr', 'kind' => 'doctor']));
        $foreignTest = $this->asSystem(fn () => $this->ins('tests', ['company_id' => $other['company']->id, 'department_id' => $this->ins('departments', ['company_id' => $other['company']->id, 'code' => 'D', 'name' => 'D']), 'code' => 'FT', 'name' => 'Foreign', 'base_price' => 1]));
        $o = $this->owner();

        $this->assertSame(0, $this->as($o)->getJson($this->api('masters/referrers?filter[search]=Secret'))->json('total'));
        $this->as($o)->getJson($this->api("catalog/tests/{$foreignTest}"))->assertNotFound();
        $this->as($o)->patchJson($this->api("catalog/tests/{$foreignTest}"), ['name' => 'x'])->assertNotFound();
        $this->as($o)->deleteJson($this->api("catalog/tests/{$foreignTest}"))->assertNotFound();
        $this->as($o)->postJson($this->api('catalog/tests'), ['code' => 'NEW', 'name' => 'n', 'department_id' => DB::table('departments')->where('company_id', $other['company']->id)->value('id')])->assertStatus(422);
        $names = collect($this->as($o)->getJson($this->api('lookups/tests?q=Foreign'))->json('data'))->pluck('name');
        $this->assertNotContains('Foreign', $names);
    }

    // ---- instruments ----------------------------------------------------------------------------------------------------------

    public function test_instrument_key_is_shown_once_stored_encrypted_and_audited(): void
    {
        $o = $this->owner();
        $id = $this->as($o)->postJson($this->api('instruments'), ['code' => 'HEM1', 'name' => 'Sysmex', 'interface_type' => 'astm', 'branch_id' => $this->lab['branch']->id])->assertCreated()->json('data.id');
        $r = $this->as($o)->postJson($this->api("instruments/{$id}/rotate-key"))->assertOk();
        $secret = $r->json('data.api_secret');
        $this->assertSame(48, strlen($secret));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertNotSame($secret, DB::table('instruments')->where('id', $id)->value('api_secret'));
        $this->assertStringNotContainsString($secret, $this->as($o)->getJson($this->api("instruments/{$id}"))->getContent());
        $this->assertStringNotContainsString($secret, $this->as($o)->getJson($this->api('instruments'))->getContent());
        $this->assertGreaterThan(0, DB::table('audit_logs')->where('auditable_id', $id)->count());
        $pid = $this->lab['params']['hb'];
        $this->as($o)->postJson($this->api("instruments/{$id}/maps"), ['parameter_id' => $pid, 'analyzer_code' => 'HGB'])->assertCreated();
        $this->as($o)->postJson($this->api("instruments/{$id}/maps"), ['parameter_id' => $pid, 'analyzer_code' => 'HGB2'])->assertStatus(422);
        $this->as($this->lab['tech'])->postJson($this->api("instruments/{$id}/rotate-key"))->assertForbidden();
    }

    // ---- inventory ------------------------------------------------------------------------------------------------------------

    private function stockItem(): array
    {
        $o = $this->owner();
        $sup = $this->as($o)->postJson($this->api('masters/suppliers'), ['code' => 'S1', 'name' => 'Supplier'])->assertCreated()->json('data.id');
        $item = $this->as($o)->postJson($this->api('masters/items'), ['sku' => 'RGT1', 'name' => 'Reagent', 'category' => 'reagent', 'uom' => 'box', 'reorder_level' => 5])->assertCreated()->json('data.id');

        return [$sup, $item];
    }

    public function test_purchase_order_to_goods_receipt_creates_batch_and_ledger_rows(): void
    {
        $o = $this->owner();
        [$sup, $item] = $this->stockItem();
        $po = $this->as($o)->postJson($this->api('inventory/purchase-orders'), ['supplier_id' => $sup, 'lines' => [['item_id' => $item, 'qty_ordered' => 10, 'unit_cost' => 100]]])->assertCreated();
        $poId = $po->json('data.id');
        $this->assertNotEmpty($po->json('data.po_no'));
        $this->as($o)->postJson($this->api("inventory/purchase-orders/{$poId}/send"))->assertOk();
        $line = DB::table('purchase_order_lines')->where('purchase_order_id', $poId)->value('id');
        $this->as($o)->postJson($this->api("inventory/purchase-orders/{$poId}/receive"), ['lines' => [['line_id' => $line, 'qty' => 12, 'batch_no' => 'B1']]])->assertStatus(422);
        $grn = $this->as($o)->postJson($this->api("inventory/purchase-orders/{$poId}/receive"), ['lines' => [['line_id' => $line, 'qty' => 4, 'batch_no' => 'B1', 'expiry_date' => now()->addMonths(6)->toDateString()]]])->assertCreated();
        $this->assertSame('partially_received', $grn->json('data.status'));
        $batch = DB::table('stock_batches')->where('item_id', $item)->first();
        $this->assertEquals(4, $batch->quantity_on_hand);
        $this->assertSame(1, DB::table('stock_movements')->where('batch_id', $batch->id)->where('movement_type', 'receipt')->count());
        $this->as($o)->postJson($this->api("inventory/purchase-orders/{$poId}/receive"), ['lines' => [['line_id' => $line, 'qty' => 6, 'batch_no' => 'B2']]])->assertCreated();
        $this->assertSame('received', DB::table('purchase_orders')->where('id', $poId)->value('status'));
    }

    public function test_stock_cannot_go_negative_and_adjustments_need_a_note_and_permission(): void
    {
        $o = $this->owner();
        [, $item] = $this->stockItem();
        $b = $this->as($o)->postJson($this->api('inventory/opening'), ['item_id' => $item, 'batch_no' => 'O1', 'quantity' => 5])->assertCreated()->json('data.id');
        $this->as($o)->postJson($this->api("inventory/batches/{$b}/adjust"), ['type' => 'issue', 'quantity' => 6])->assertStatus(409);
        $this->as($o)->postJson($this->api("inventory/batches/{$b}/adjust"), ['type' => 'wastage', 'quantity' => 1])->assertStatus(422);
        $this->as($o)->postJson($this->api("inventory/batches/{$b}/adjust"), ['type' => 'wastage', 'quantity' => 1, 'note' => 'dropped'])->assertOk();
        $this->assertEquals(4, DB::table('stock_batches')->where('id', $b)->value('quantity_on_hand'));
        $stock = $this->as($o)->getJson($this->api('inventory/stock?filter[search]=RGT'))->assertOk();
        $this->assertSame('low', $stock->json('data.0.status'));
        $this->as($o)->getJson($this->api('inventory/stock?filter[search]=RGT&filter[state]=low'))->assertOk()->assertJsonCount(1, 'data');
        $this->as($o)->getJson($this->api('inventory/batches?filter[state]=quarantined'))->assertOk()->assertJsonCount(0, 'data');
        $this->as($o)->postJson($this->api("inventory/batches/{$b}/quarantine"), ['on' => true])->assertOk();
        $this->as($o)->getJson($this->api('inventory/batches?filter[state]=quarantined'))->assertOk()->assertJsonPath('data.0.id', $b);
        $this->as($o)->getJson($this->api('inventory/batches?filter[state]=usable'))->assertOk()->assertJsonMissing(['id' => $b]);
        $this->as($o)->postJson($this->api("inventory/batches/{$b}/adjust"), ['type' => 'issue', 'quantity' => 1])->assertStatus(422);
        $alerts = $this->as($o)->getJson($this->api('inventory/alerts'))->assertOk();
        $this->assertNotEmpty($alerts->json());
    }

    // ---- QC -------------------------------------------------------------------------------------------------------------------

    public function test_westgard_rules_flag_runs_and_failed_runs_need_corrective_action(): void
    {
        $o = $this->owner();
        $pid = $this->lab['params']['glu'];
        $m = $this->as($o)->postJson($this->api('masters/qc-materials'), ['name' => 'Ctrl N', 'lot_no' => 'L1', 'level' => 1])->assertCreated()->json('data.id');
        $this->as($o)->putJson($this->api("qc/materials/{$m}/targets"), ['parameter_id' => $pid, 'mean' => 100, 'sd' => 2])->assertCreated();
        $post = fn (float $v) => $this->as($o)->postJson($this->api('qc/runs'), ['material_id' => $m, 'results' => [['parameter_id' => $pid, 'value' => $v]]])->assertCreated()->json('data');

        $this->assertSame('pass', $post(100.5)['status']);
        $this->assertSame('warning', $post(104.4)['status']);      // 1-2s
        $r = $post(111);                                           // 1-3s
        $this->assertSame('fail', $r['status']);
        $this->as($o)->postJson($this->api("qc/runs/{$r['id']}/review"), [])->assertStatus(422);
        $this->as($o)->postJson($this->api("qc/runs/{$r['id']}/review"), ['corrective_action' => 'Recalibrated and reran controls.'])->assertOk();
        $this->assertNotNull(DB::table('qc_runs')->where('id', $r['id'])->value('reviewed_at'));
        $chart = $this->as($o)->getJson($this->api("qc/chart?material_id={$m}&parameter_id={$pid}"))->assertOk();
        $this->assertSame(3, count($chart->json('data.points')));
    }

    public function test_two_consecutive_results_beyond_2sd_on_the_same_side_trip_2_2s(): void
    {
        $o = $this->owner();
        $pid = $this->lab['params']['glu'];
        $m = $this->as($o)->postJson($this->api('masters/qc-materials'), ['name' => 'Ctrl', 'lot_no' => 'L2', 'level' => 1])->json('data.id');
        $this->as($o)->putJson($this->api("qc/materials/{$m}/targets"), ['parameter_id' => $pid, 'mean' => 100, 'sd' => 2]);
        $run = fn (float $v) => $this->as($o)->postJson($this->api('qc/runs'), ['material_id' => $m, 'results' => [['parameter_id' => $pid, 'value' => $v]]])->json('data.status');
        $this->assertSame('warning', $run(104.5));
        $this->assertSame('fail', $run(104.6));
    }

    // ---- dashboard ------------------------------------------------------------------------------------------------------------

    public function test_dashboard_is_role_aware_and_within_the_query_budget(): void
    {
        $lab = $this->lab;
        $date = now()->toDateString();
        $this->ins('daily_branch_stats', ['company_id' => $lab['company']->id, 'branch_id' => $lab['branch']->id, 'stat_date' => $date, 'orders_count' => 10, 'net_amount' => 5000, 'collected_amount' => 4000]);
        $this->ins('daily_department_stats', ['company_id' => $lab['company']->id, 'branch_id' => $lab['branch']->id, 'department_id' => $lab['hem']->id, 'stat_date' => $date, 'items_ordered' => 20, 'items_approved' => 18, 'avg_tat_minutes' => 120]);

        $full = $this->as($this->owner())->getJson('/admin/api/dashboard')->assertOk();
        $this->assertEquals(10, $full->json('sections.activity.orders.value'));
        $this->assertEquals(5000, $full->json('sections.revenue.net.value'));
        $this->assertArrayHasKey('live', $full->json('sections'));

        $recep = $this->as($lab['reception'])->getJson('/admin/api/dashboard')->assertOk();
        $this->assertArrayNotHasKey('revenue', $recep->json('sections'));
        $this->assertArrayNotHasKey('referrers', $recep->json('sections'));

        $this->assertQueryCountAtMost(12, fn () => $this->as($this->owner())->getJson('/admin/api/dashboard?from='.now()->subDays(60)->toDateString())->assertOk(), 'whole request incl. auth');
        $service = app(DashboardService::class);
        $perms = $this->owner()->getAllPermissions()->pluck('name')->all();
        $this->inLab($lab, fn () => $this->assertQueryCountAtMost(6, fn () => $service->build($this->owner(), null, null, null, $perms), 'dashboard service'));   // 6 = 5 + the company timezone that defines "today"
    }

    // ---- price import ---------------------------------------------------------------------------------------------------------

    public function test_price_csv_import_dry_run_then_apply(): void
    {
        $o = $this->owner();
        $list = $this->lab['price_list_id'];
        $csv = "code,price\nHB,310\nWBC,260\nNOPE,5\n";
        $file = fn () => UploadedFile::fake()->createWithContent('prices.csv', $csv);
        $dry = $this->as($o)->post($this->api("catalog/price-lists/{$list}/import"), ['file' => $file(), 'dry_run' => 1], ['Accept' => 'application/json'])->assertOk();
        $this->assertEquals(300, DB::table('price_list_items')->where('price_list_id', $list)->where('test_id', $this->lab['hb']->id)->value('price'));
        $this->assertNotEmpty($dry->json('data'));
        $this->as($o)->post($this->api("catalog/price-lists/{$list}/import"), ['file' => $file()], ['Accept' => 'application/json'])->assertOk();
        $this->assertEquals(310, DB::table('price_list_items')->where('price_list_id', $list)->where('test_id', $this->lab['hb']->id)->value('price'));
    }
}
