<?php

namespace Tests\Feature\MultiBranch;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/** A branch-limited user must not read, list, search or write another branch's documents (and nothing at all of another company). */
class BranchIsolationTest extends TestCase
{
    use BuildsMultiBranchWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    /** list payloads are either {data: [...]} or {<name>: {data: [...]}} (paginator) or {<name>: [...]} */
    public static function rows(array $json): array
    {
        if (isset($json['data']) && is_array($json['data'])) {
            return $json['data'];
        }
        foreach ($json as $v) {
            if (is_array($v) && isset($v['data']) && is_array($v['data'])) {
                return $v['data'];
            }
        }
        foreach ($json as $v) {
            if (is_array($v) && array_is_list($v) && ($v === [] || is_array($v[0] ?? null))) {
                return $v;
            }
        }

        return [];
    }

    private function ids(array $json, string $key = 'id'): array
    {
        return array_column(self::rows($json), $key);
    }

    public function test_read_endpoints_return_404_for_the_other_branchs_documents(): void
    {
        $d2 = $this->w['A']['d'][2];
        $lim = $this->w['A']['lim'][1];

        foreach ([
            "/lab/orders/{$d2['order']}", "/orders/{$d2['order']}", "/lab/orders/{$d2['order']}/receipt", "/lab/orders/{$d2['order']}/results",
            "/lab/invoices/{$d2['invoice']}", "/billing/invoices/{$d2['invoice']}", "/print/invoices/{$d2['invoice']}",
            "/lab/samples/barcode/{$d2['barcodes'][0]}", "/lab/shifts/{$d2['shift']}/summary",
            "/reports/{$d2['report']}", "/reports/{$d2['report']}/pdf", "/reports/{$d2['report']}/download", "/reports/{$d2['report']}/deliveries",
            "/orders/{$d2['report_order']}/report-preview", "/lab/results/{$d2['result']}/amendments", "/lab/narrative/{$d2['report_item']}",
            "/lab/patients/{$this->w['B']['patient']->id}", "/lab/patients/{$this->w['B']['patient']->id}/timeline",
        ] as $url) {
            $this->as($lim)->get($url)->assertNotFound();
        }
    }

    public function test_write_endpoints_cannot_touch_the_other_branchs_documents(): void
    {
        $d2 = $this->w['A']['d'][2];
        $lim = $this->w['A']['lim'][1];
        $before = [
            DB::table('payments')->count(), DB::table('samples')->where('status', 'collected')->count(),
            DB::table('invoices')->where('id', $d2['invoice'])->value('amount_paid'), DB::table('orders')->where('id', $d2['order'])->value('status'),
        ];

        $calls = [
            ['post', "/lab/invoices/{$d2['invoice']}/payments", ['method' => 'cash', 'amount' => 10]],
            ['post', "/lab/invoices/{$d2['invoice']}/waive", ['reason' => 'x']],
            ['post', "/lab/orders/{$d2['order']}/cancel", ['reason' => 'because']],
            ['put', "/lab/orders/{$d2['order']}", ['clinical_notes' => 'hacked']],
            ['post', "/lab/samples/{$d2['samples'][0]}/receive", []],
            ['post', "/lab/samples/{$d2['samples'][0]}/collect", []],
            ['post', "/lab/samples/{$d2['samples'][0]}/reject", ['reason_id' => $this->w['A']['d'][2]['order'], 'note' => 'x']],
            ['post', "/lab/orders/{$d2['report_order']}/results/approve", []],
            ['post', "/lab/orders/{$d2['report_order']}/results/verify", []],
            ['post', "/lab/results/{$d2['result']}/amend", ['value' => '1', 'reason' => 'abc abc']],
            ['post', "/lab/results/{$d2['result']}/critical-call", ['notified_to' => 'Dr X']],
            ['post', "/reports/{$d2['report']}/release", []],
            ['post', "/reports/{$d2['report']}/regenerate", []],
            ['post', "/reports/{$d2['report']}/verification-link", []],
            ['post', "/orders/{$d2['report_order']}/reports", []],
            ['post', "/lab/shifts/{$d2['shift']}/close", ['counted_cash' => 0]],
            ['delete', "/attachments/{$d2['attachment']}", []],
            ['post', "/attachments/{$d2['attachment']}/link", []],
        ];

        foreach ($calls as [$m, $url, $body]) {
            $status = $this->as($lim)->{$m.'Json'}($url, $body)->getStatusCode();
            $this->assertContains($status, [403, 404, 422], "{$m} {$url} answered {$status}");
            $this->assertNotContains($status, [200, 201], "{$m} {$url}");
        }

        $this->assertSame($before, [
            DB::table('payments')->count(), DB::table('samples')->where('status', 'collected')->count(),
            DB::table('invoices')->where('id', $d2['invoice'])->value('amount_paid'), DB::table('orders')->where('id', $d2['order'])->value('status'),
        ]);
        $this->assertTrue(DB::table('attachments')->where('id', $d2['attachment'])->whereNull('deleted_at')->exists());
    }

    public function test_list_endpoints_show_only_the_users_branch(): void
    {
        foreach ([1, 2] as $i) {
            $o = $i === 1 ? 2 : 1;
            $mine = $this->w['A']['d'][$i];
            $theirs = $this->w['A']['d'][$o];
            $u = $this->w['A']['lim'][$i];

            $orders = $this->ids($this->as($u)->getJson('/lab/orders?per_page=100')->assertOk()->json());
            $this->assertContains($mine['order'], $orders);
            $this->assertNotContains($theirs['order'], $orders);
            $this->assertNotContains($theirs['report_order'], $orders);

            $inv = $this->ids($this->as($u)->getJson('/lab/invoices?per_page=100')->assertOk()->json());
            $this->assertContains($mine['invoice'], $inv);
            $this->assertNotContains($theirs['invoice'], $inv);

            $s = $this->ids($this->as($u)->getJson('/lab/samples?per_page=100')->assertOk()->json());
            $this->assertContains($mine['samples'][0], $s);
            $this->assertNotContains($theirs['samples'][0], $s);

            $r = $this->ids($this->as($u)->getJson('/reports/list?per_page=100')->assertOk()->json());
            $this->assertContains($mine['report'], $r);
            $this->assertNotContains($theirs['report'], $r);

            $sh = $this->ids($this->as($u)->getJson('/lab/shifts?per_page=100')->assertOk()->json());
            $this->assertNotContains($theirs['shift'], $sh);

            // a filter that names the other branch's ids must come back empty, not leak
            $this->assertSame([], $this->ids($this->as($u)->getJson("/lab/samples?filter[order_id]={$theirs['order']}")->assertOk()->json()));
            $this->assertSame([], $this->ids($this->as($u)->getJson("/lab/samples?filter[branch_id]={$this->w['A']['br'][$o]->id}")->assertOk()->json()));
            $this->assertSame([], $this->ids($this->as($u)->getJson("/reports/list?filter[order_id]={$theirs['report_order']}")->assertOk()->json()));
        }
    }

    public function test_patient_is_company_level_so_every_branch_finds_the_same_patient_but_never_the_other_company(): void
    {
        $p = $this->w['A']['patient'];

        foreach ([1, 2] as $i) {
            $u = $this->w['A']['rec'][$i];
            $this->as($u)->getJson("/lab/patients/{$p->id}")->assertOk();
            $found = $this->ids($this->as($u)->getJson('/lab/patients/search?q='.urlencode($p->name))->assertOk()->json());
            $this->assertContains($p->id, $found);
            $this->assertSame([], self::rows($this->as($u)->getJson('/lab/patients/search?q='.urlencode($this->w['B']['patient']->name))->assertOk()->json()));
            $this->as($u)->getJson("/lab/patients/{$this->w['B']['patient']->id}")->assertNotFound();
        }
    }

    public function test_user_without_any_branch_row_sees_and_writes_nothing_branch_level(): void
    {
        $u = $this->w['A']['nobranch'];
        $d1 = $this->w['A']['d'][1];

        $this->assertSame([], self::rows($this->as($u)->getJson('/lab/orders?per_page=100')->assertOk()->json()));
        $this->assertSame([], self::rows($this->as($u)->getJson('/lab/invoices?per_page=100')->assertOk()->json()));
        $this->assertSame([], self::rows($this->as($u)->getJson('/lab/samples?per_page=100')->assertOk()->json()));
        $this->as($u)->getJson("/lab/orders/{$d1['order']}")->assertNotFound();
        $this->as($u)->getJson("/lab/invoices/{$d1['invoice']}")->assertNotFound();
        $this->as($u)->getJson("/lab/samples/barcode/{$d1['barcodes'][0]}")->assertNotFound();
        $this->as($u)->postJson("/lab/invoices/{$d1['invoice']}/payments", ['method' => 'cash', 'amount' => 10])->assertNotFound();
    }

    public function test_user_without_any_branch_cannot_create_an_order(): void
    {
        $before = DB::table('orders')->count();
        $res = $this->as($this->w['A']['nobranch'])->postJson('/lab/orders', [
            'patient_id' => $this->w['A']['patient']->id, 'items' => [['type' => 'test', 'id' => $this->w['A']['cat']['hb']->id]],
        ]);
        $res->assertStatus(422);
        $this->assertSame($before, DB::table('orders')->count());
    }

    public function test_forged_session_branch_is_ignored_for_a_limited_user(): void
    {
        $u = $this->w['A']['rec'][1];
        $d2 = $this->w['A']['d'][2];
        $this->flushSession();
        $res = $this->as($u)->withSession(['current_branch_id' => $this->w['A']['br'][2]->id])->getJson('/lab/orders?per_page=100')->assertOk();
        $this->assertNotContains($d2['order'], $this->ids($res->json()));

        $res = $this->as($u)->withSession(['current_branch_id' => $this->w['B']['br'][1]->id])->getJson('/lab/orders?per_page=100')->assertOk();
        $this->assertContains($this->w['A']['d'][1]['order'], $this->ids($res->json()));
    }

    public function test_cannot_create_an_order_in_a_branch_you_do_not_have_even_with_a_forged_session(): void
    {
        $u = $this->w['A']['rec'][1];
        $before = DB::table('orders')->where('branch_id', $this->w['A']['br'][2]->id)->count();
        $this->as($u)->withSession(['current_branch_id' => $this->w['A']['br'][2]->id])->postJson('/lab/orders', [
            'patient_id' => $this->w['A']['patient']->id, 'items' => [['type' => 'test', 'id' => $this->w['A']['cat']['hb']->id]],
        ]);
        $this->assertSame($before, DB::table('orders')->where('branch_id', $this->w['A']['br'][2]->id)->count());
    }

    public function test_branch_switcher_rules(): void
    {
        $rec = $this->w['A']['rec'][1];
        $multi = $this->w['A']['multi'];
        $a2 = $this->w['A']['br'][2]->id;

        // not allowed: another branch of mine that I lack, another company's branch, "all branches" without view_all
        $this->as($rec)->postJson('/branch/switch', ['branch_id' => $a2])->assertStatus(422);
        $this->as($rec)->postJson('/branch/switch', ['branch_id' => $this->w['B']['br'][1]->id])->assertStatus(422);
        $this->as($rec)->postJson('/branch/switch', ['branch_id' => null])->assertStatus(422);
        $this->as($rec)->postJson('/branch/switch', ['branch_id' => 'not-a-uuid'])->assertStatus(422);

        // allowed for the 2-branch user: lists change with the switch, and the switch is audited with the target branch
        $this->as($multi);
        $this->postJson('/branch/switch', ['branch_id' => $a2])->assertRedirect();
        $ids = $this->ids($this->getJson('/lab/orders?per_page=100')->assertOk()->json());
        $this->assertContains($this->w['A']['d'][2]['order'], $ids);
        $this->assertNotContains($this->w['A']['d'][1]['order'], $ids);
        $this->postJson('/branch/switch', ['branch_id' => $this->w['A']['br'][1]->id])->assertRedirect();
        $ids = $this->ids($this->getJson('/lab/orders?per_page=100')->assertOk()->json());
        $this->assertContains($this->w['A']['d'][1]['order'], $ids);
        $this->assertNotContains($this->w['A']['d'][2]['order'], $ids);

        $this->assertGreaterThanOrEqual(2, DB::table('audit_logs')->where('company_id', $this->w['A']['company']->id)->where('user_id', $multi->id)->where('event', 'branch_switch')->count());
    }

    public function test_view_all_users_can_see_all_branches_of_their_company_but_never_the_other_company(): void
    {
        $owner = $this->w['A']['owner'];
        $this->as($owner)->postJson('/branch/switch', ['branch_id' => null])->assertRedirect();
        $ids = $this->ids($this->getJson('/lab/orders?per_page=100')->assertOk()->json());
        $this->assertContains($this->w['A']['d'][1]['order'], $ids);
        $this->assertContains($this->w['A']['d'][2]['order'], $ids);
        $this->assertNotContains($this->w['B']['d'][1]['order'], $ids);
        $this->assertNotContains($this->w['B']['d'][2]['order'], $ids);

        // all-branches view is read-only: a concrete branch is required to write
        $this->postJson('/lab/orders', ['patient_id' => $this->w['A']['patient']->id, 'items' => [['type' => 'test', 'id' => $this->w['A']['cat']['hb']->id]]])->assertStatus(422);
    }

    public function test_notifications_are_private_to_their_user(): void
    {
        $n1 = $this->w['A']['d'][1]['notification'];
        $n2 = $this->w['A']['d'][2]['notification'];
        $u1 = $this->w['A']['rec'][1];

        $mine = $this->ids($this->as($u1)->getJson('/lab/notifications')->assertOk()->json());
        $this->assertContains($n1, $mine);
        $this->assertNotContains($n2, $mine);

        $this->as($u1)->postJson('/lab/notifications/read', ['ids' => [$n2]]);
        $this->assertNull(DB::table('notifications')->where('id', $n2)->value('read_at'), 'marking another user\'s notification must be a no-op');

        $b = $this->w['B']['d'][1]['notification'];
        $this->as($this->w['A']['owner'])->postJson('/lab/notifications/read', ['ids' => [$b]]);
        $this->assertNull(DB::table('notifications')->where('id', $b)->value('read_at'));
    }

    public function test_attachment_signed_urls_respect_branch_company_and_user(): void
    {
        $d1 = $this->w['A']['d'][1];
        $d2 = $this->w['A']['d'][2];
        $rec1 = $this->w['A']['rec'][1];

        // own file: link works and the signed url downloads
        $link = $this->as($rec1)->postJson("/attachments/{$d1['attachment']}/link")->assertOk()->json('data.download.url');
        $this->as($rec1)->get($link)->assertOk();

        // the other branch's attachment: no link, and a link minted for a user who HAS access cannot be used by a limited user
        $this->as($rec1)->postJson("/attachments/{$d2['attachment']}/link")->assertNotFound();
        $this->as($this->w['A']['owner'])->postJson('/branch/switch', ['branch_id' => $this->w['A']['br'][2]->id]);
        $owner2 = URL::temporarySignedRoute('attachments.download', now()->addMinutes(5), ['attachment' => $d2['attachment'], 'u' => $rec1->id]);
        $this->as($rec1)->get($owner2)->assertNotFound();

        // tampered signature / other user's id / other company's user
        $this->as($rec1)->get($link.'x')->assertForbidden();
        $this->as($this->w['A']['rec'][2])->get($link)->assertForbidden();
        $b = URL::temporarySignedRoute('attachments.download', now()->addMinutes(5), ['attachment' => $d1['attachment'], 'u' => $this->w['B']['owner']->id]);
        $this->as($this->w['B']['owner'])->get($b)->assertNotFound();
        $this->as($this->w['A']['rec'][1])->get(URL::temporarySignedRoute('attachments.download', now()->subMinute(), ['attachment' => $d1['attachment'], 'u' => $rec1->id]))->assertForbidden();
    }

    public function test_attachment_index_and_upload_to_a_foreign_order_is_rejected(): void
    {
        $rec1 = $this->w['A']['rec'][1];
        $d2 = $this->w['A']['d'][2];

        $this->as($rec1)->getJson("/attachments?attachable_type=order&attachable_id={$d2['order']}")->assertStatus(422);
        $this->as($rec1)->getJson("/attachments?attachable_type=order&attachable_id={$this->w['B']['d'][1]['order']}")->assertStatus(422);
        $this->as($rec1)->post('/attachments', [
            'kind' => 'order_file', 'file' => UploadedFile::fake()->createWithContent('x.png', $this->png()), 'attachable_type' => 'order', 'attachable_id' => $d2['order'],
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(1, DB::table('attachments')->where('attachable_id', $d2['order'])->count());
    }
}
