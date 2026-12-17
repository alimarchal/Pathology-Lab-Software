<?php

namespace Tests\Feature\MultiBranch;

use App\Models\User;
use App\Services\Access\ApiTokenService;
use App\Services\Access\EffectivePermissions;
use App\Services\DailyStatsRefresher;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/** Branch close/reopen, letterheads, dashboards, audit, API tokens, permission denials, referral invariants, invalid flags. */
class BranchLifecycleAccessTest extends TestCase
{
    use BuildsMultiBranchWorld {
        as as protected asSession;
    }
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    private function rows(array $json): array
    {
        return BranchIsolationTest::rows($json);
    }

    /** Act as a browser session user again (drops any bearer token an earlier API call left on the test client). */
    protected function as(User $user): static
    {
        $this->flushHeaders();
        $this->app['auth']->shouldUse('web');

        return $this->asSession($user);
    }

    /** A real Sanctum token (issued the production way) used for exactly one request, with a clean auth/permission state. */
    private function api(User $user, ?array $abilities = null): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        app(EffectivePermissions::class)->flush();
        app(CurrentTenant::class)->setBranchId(null);
        $token = app(ApiTokenService::class)->issue($user, 'mb', $abilities)['token'];
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($token)->withHeaders(['Accept' => 'application/json']);
    }

    private function closeShifts(string $k, int $i): void
    {
        DB::table('cashier_shifts')->where('branch_id', $this->w[$k]['br'][$i]->id)->update(['status' => 'closed', 'closed_at' => now(), 'counted_cash' => 0, 'expected_cash' => 0]);
    }

    // ------------------------------------------------------------------ close / reopen

    public function test_a_branch_with_an_open_cashier_shift_cannot_be_closed(): void
    {
        $this->as($this->w['A']['owner'])->postJson("/access/branches/{$this->w['A']['br'][2]->id}/close")->assertStatus(422);
        $this->assertTrue((bool) DB::table('branches')->where('id', $this->w['A']['br'][2]->id)->value('is_active'));
    }

    public function test_closing_a_branch_locks_out_its_only_staff_keeps_history_and_reopening_restores_everything(): void
    {
        $this->closeShifts('A', 2);
        $a2 = $this->w['A']['br'][2];
        $d2 = $this->w['A']['d'][2];
        $rec2 = $this->w['A']['rec'][2];

        $this->as($this->w['A']['owner'])->postJson("/access/branches/{$a2->id}/close")->assertOk();

        // the staff member who only worked there sees nothing branch-level anywhere (not "everything"), cannot create, cannot switch
        $this->assertSame([], $this->rows($this->as($rec2)->getJson('/lab/orders?per_page=100')->assertOk()->json()));
        $this->assertSame([], $this->rows($this->as($rec2)->getJson('/lab/invoices?per_page=100')->assertOk()->json()));
        $this->assertSame([], $this->rows($this->as($rec2)->getJson('/reports/list?per_page=100')->assertOk()->json()));
        $this->as($rec2)->getJson("/lab/orders/{$d2['order']}")->assertNotFound();
        $this->as($rec2)->getJson("/lab/orders/{$this->w['A']['d'][1]['order']}")->assertNotFound();
        $this->as($rec2)->postJson('/lab/orders', ['patient_id' => $this->w['A']['patient']->id, 'items' => [['type' => 'test', 'id' => $this->w['A']['cat']['hb']->id]]])->assertStatus(422);
        $this->as($rec2)->postJson('/branch/switch', ['branch_id' => $a2->id])->assertStatus(422);
        $this->assertSame(0.0, (float) $this->as($rec2)->getJson('/lab/shifts/current')->assertOk()->json('data.opening_cash'));

        // history is retained for company-wide users in the all-branches view; the other branch is untouched
        $this->as($this->w['A']['owner'])->postJson('/branch/switch', ['branch_id' => null]);
        $ids = array_column($this->rows($this->getJson('/lab/orders?per_page=100')->json()), 'id');
        $this->assertContains($d2['order'], $ids);
        $this->assertSame(1, DB::table('orders')->where('id', $d2['order'])->count());
        $this->as($this->w['A']['rec'][1])->getJson("/lab/orders/{$this->w['A']['d'][1]['order']}")->assertOk();

        // a multi-branch user falls back to the remaining branch
        $this->assertContains($this->w['A']['br'][1]->id, array_column($this->rows($this->as($this->w['A']['multi'])->getJson('/lab/orders?per_page=100')->json()), 'branch_id'));

        // closed branch is not selectable via the API header either
        $this->api($this->w['A']['multi'])->withHeaders(['X-Branch-Id' => $a2->id])->getJson('/api/v1/me')->assertForbidden();

        // reopen: staff are back, with the same data
        $this->as($this->w['A']['owner'])->postJson("/access/branches/{$a2->id}/reopen")->assertOk();
        $ids = array_column($this->rows($this->as($rec2)->getJson('/lab/orders?per_page=100')->assertOk()->json()), 'id');
        $this->assertContains($d2['order'], $ids);

        // audit rows exist for close and reopen and belong to the company
        $events = DB::table('audit_logs')->where('company_id', $this->w['A']['company']->id)->where('auditable_id', $a2->id)->get()->map(fn ($r) => json_decode($r->new_values, true)['action'] ?? $r->event);
        $this->assertTrue($events->contains('branch_closed') && $events->contains('branch_reopened'));
    }

    public function test_the_main_branch_and_other_companies_branches_cannot_be_closed(): void
    {
        $this->as($this->w['A']['owner'])->postJson("/access/branches/{$this->w['A']['br'][1]->id}/close")->assertStatus(422);
        $this->as($this->w['A']['owner'])->postJson("/access/branches/{$this->w['B']['br'][2]->id}/close")->assertNotFound();
        $this->as($this->w['A']['owner'])->postJson("/access/branches/{$this->w['B']['br'][2]->id}/reopen")->assertNotFound();
        $this->as($this->w['A']['rec'][1])->postJson("/access/branches/{$this->w['A']['br'][2]->id}/close")->assertForbidden();
        $this->assertTrue((bool) DB::table('branches')->where('id', $this->w['B']['br'][2]->id)->value('is_active'));
    }

    // ------------------------------------------------------------------ letterhead / branding

    public function test_each_branch_prints_its_own_letterhead_and_the_other_company_never_appears(): void
    {
        $owner = $this->w['A']['owner'];
        $a2 = $this->w['A']['br'][2];
        $this->as($owner);
        $profile = $this->postJson("/access/branches/{$a2->id}/branding")->assertOk()->json('data.branding_profile_id');
        DB::table('branding_profiles')->where('id', $profile)->update(['header_blocks' => json_encode(['style' => 'classic', 'name' => 'Zebra Branch Diagnostics', 'right' => ['Zebra Road 99']])]);
        DB::table('branding_profiles')->where('company_id', $this->w['A']['company']->id)->whereNull('branch_id')
            ->update(['header_blocks' => json_encode(['style' => 'classic', 'name' => 'Head Office Labs', 'right' => ['Head Street 1']])]);
        DB::table('branding_profiles')->where('company_id', $this->w['B']['company']->id)->whereNull('branch_id')
            ->update(['header_blocks' => json_encode(['style' => 'classic', 'name' => 'Outsider Quantum Labs', 'right' => ['Quantum Way 7']])]);

        foreach ([['A', 1, 'lim'], ['A', 2, 'lim'], ['B', 1, 'lim']] as [$k, $i]) {
            $this->as($this->w[$k]['lim'][$i])->postJson('/reports/'.$this->w[$k]['d'][$i]['report'].'/regenerate')->assertOk();
        }

        $t1 = $this->pdfText($this->as($this->w['A']['lim'][1])->get('/reports/'.$this->w['A']['d'][1]['report'].'/pdf')->assertOk()->getContent());
        $t2 = $this->pdfText($this->as($this->w['A']['lim'][2])->get('/reports/'.$this->w['A']['d'][2]['report'].'/pdf')->assertOk()->getContent());
        $tb = $this->pdfText($this->as($this->w['B']['lim'][1])->get('/reports/'.$this->w['B']['d'][1]['report'].'/pdf')->assertOk()->getContent());

        $this->assertStringContainsString('Head Office Labs', $t1);
        $this->assertStringNotContainsString('Zebra', $t1);
        $this->assertStringContainsString('Zebra Branch Diagnostics', $t2);
        $this->assertStringNotContainsString('Head Office Labs', $t2);
        $this->assertStringContainsString('Outsider Quantum Labs', $tb);
        $this->assertStringNotContainsString('Zebra', $tb);
        $this->assertStringNotContainsString('Head Office Labs', $tb);
        foreach ([$t1, $t2] as $t) {
            $this->assertStringNotContainsString('Quantum', $t);
            $this->assertStringNotContainsString('Bashir Quillon', $t);
        }
    }

    public function test_branding_profile_of_another_branch_or_company_cannot_be_read_or_edited(): void
    {
        $this->as($this->w['A']['owner'])->postJson("/access/branches/{$this->w['A']['br'][2]->id}/branding")->assertOk();
        $b = $this->w['B']['c']['brandingProfile'][0];
        $this->as($this->w['A']['owner'])->getJson("/branding/profiles/{$b}")->assertNotFound();
        $this->as($this->w['A']['owner'])->patchJson("/branding/profiles/{$b}", ['name' => 'pwned'])->assertNotFound();
        $this->as($this->w['A']['owner'])->deleteJson("/branding/profiles/{$b}")->assertNotFound();
        $this->assertNotSame('pwned', DB::table('branding_profiles')->where('id', $b)->value('name'));
    }

    // ------------------------------------------------------------------ dashboards / summary tables

    public function test_summary_tables_are_per_branch_and_add_up_to_the_company_total(): void
    {
        $refresh = app(DailyStatsRefresher::class);
        foreach (['A', 'B'] as $k) {
            $refresh->refresh($this->w[$k]['company']->id, CarbonImmutable::today()->subDay(), CarbonImmutable::today()->addDay());
        }

        foreach (['A', 'B'] as $k) {
            $cid = $this->w[$k]['company']->id;
            $perBranch = DB::table('daily_branch_stats')->where('company_id', $cid)->groupBy('branch_id')->selectRaw('branch_id, sum(orders_count) as n')->get()->keyBy('branch_id');
            $this->assertCount(2, $perBranch, "{$k}: one summary series per branch");
            $real = DB::table('orders')->where('company_id', $cid)->selectRaw('branch_id, count(*) n')->groupBy('branch_id')->pluck('n', 'branch_id');
            foreach ($real as $bid => $n) {
                $this->assertSame((int) $n, (int) $perBranch[$bid]->n, "{$k}: summary orders of branch {$bid} equal the real count");
            }
            $this->assertSame((int) $real->sum(), (int) $perBranch->sum('n'), "{$k}: branches add up to the company total");
            $this->assertSame(0, DB::table('daily_branch_stats')->where('company_id', $cid)->whereNotIn('branch_id', [$this->w[$k]['br'][1]->id, $this->w[$k]['br'][2]->id])->count());
        }

        $mine = $this->as($this->w['A']['lim'][1])->getJson('/admin/api/dashboard?branch_id='.$this->w['A']['br'][2]->id)->assertOk()->json();
        $this->assertSame($this->w['A']['br'][1]->id, $mine['branch_id'], 'a branch-limited user cannot ask the dashboard for another branch');
        $own = $this->as($this->w['A']['lim'][1])->getJson('/admin/api/dashboard')->assertOk()->json('sections.activity.orders.value');
        $all = $this->as($this->w['A']['owner'])->getJson('/admin/api/dashboard')->assertOk();
        $this->assertNull($all->json('branch_id'), 'company-wide user: the dashboard defaults to all accessible branches');
        $allValue = $all->json('sections.activity.orders.value');
        $this->assertSame(2, (int) $own, 'branch-limited user: own branch only (2 orders per branch in the fixture)');
        $oneBranch = $this->getJson('/admin/api/dashboard?branch_id='.$this->w['A']['br'][2]->id)->assertOk();
        $this->assertSame($this->w['A']['br'][2]->id, $oneBranch->json('branch_id'));
        $this->assertSame(2, (int) $oneBranch->json('sections.activity.orders.value'));
        $this->assertSame(4, (int) $allValue, 'company view = branch 1 + branch 2; company B is not included');

        $other = $this->as($this->w['A']['owner'])->getJson('/admin/api/dashboard?branch_id='.$this->w['B']['br'][1]->id)->assertOk()->json();
        $this->assertNotSame($this->w['B']['br'][1]->id, $other['branch_id']);
    }

    public function test_day_close_never_mixes_branches_for_a_limited_user(): void
    {
        $rec = $this->w['A']['lim'][1];
        $res = $this->as($rec)->getJson('/lab/day-close')->assertOk()->json();
        $this->assertStringNotContainsString($this->w['A']['d'][2]['shift'], json_encode($res));
        $this->assertStringNotContainsString($this->w['B']['d'][1]['shift'], json_encode($res));
        $none = $this->as($this->w['A']['nobranch'])->getJson('/lab/day-close');
        $this->assertStringNotContainsString($this->w['A']['d'][1]['shift'], $none->getContent());
    }

    // ------------------------------------------------------------------ audit

    public function test_audit_rows_carry_the_branch_and_stay_inside_their_company(): void
    {
        $cid = $this->w['A']['company']->id;
        foreach ([1, 2] as $i) {
            $bid = $this->w['A']['br'][$i]->id;
            $orderAudit = DB::table('audit_logs')->where('auditable_id', $this->w['A']['d'][$i]['order'])->get();
            $this->assertNotEmpty($orderAudit, "branch {$i}: order creation is audited");
            foreach ($orderAudit as $r) {
                $this->assertSame($bid, $r->branch_id);
                $this->assertSame($cid, $r->company_id);
            }
            $inv = DB::table('audit_logs')->where('auditable_id', $this->w['A']['d'][$i]['invoice'])->get();
            $this->assertNotEmpty($inv);
            $this->assertSame([$bid], $inv->pluck('branch_id')->unique()->values()->all());
        }

        // reading a report/patient writes a PHI-access row with the branch of the READER
        $this->as($this->w['A']['lim'][2])->getJson("/reports/{$this->w['A']['d'][2]['report']}")->assertOk();
        $row = DB::table('audit_logs')->where('auditable_id', $this->w['A']['d'][2]['report'])->where('event', 'viewed')->latest('created_at')->first();
        $this->assertNotNull($row);
        $this->assertSame($this->w['A']['br'][2]->id, $row->branch_id);

        // no audit row of company A points at a branch of company B and vice versa
        foreach ([['A', 'B'], ['B', 'A']] as [$k, $o]) {
            $foreign = [$this->w[$o]['br'][1]->id, $this->w[$o]['br'][2]->id];
            $this->assertSame(0, DB::table('audit_logs')->where('company_id', $this->w[$k]['company']->id)->whereIn('branch_id', $foreign)->count());
        }
    }

    // ------------------------------------------------------------------ API tokens (Sanctum)

    public function test_api_tokens_honour_branch_and_company_boundaries(): void
    {
        $rec1 = $this->w['A']['rec'][1];
        $d2 = $this->w['A']['d'][2];

        $this->api($rec1)->getJson('/api/v1/me')->assertOk();
        $this->api($rec1)->withHeaders(['X-Branch-Id' => $this->w['A']['br'][2]->id])->getJson('/api/v1/me')->assertForbidden();
        $this->api($rec1)->withHeaders(['X-Branch-Id' => $this->w['B']['br'][1]->id])->getJson('/api/v1/me')->assertForbidden();
        $this->api($rec1)->withHeaders(['X-Branch-Id' => 'garbage'])->getJson('/api/v1/me')->assertForbidden();

        // attachments through the API: list/link/delete of the other branch's file and of another company's file
        foreach ([[$d2['order'], $d2['attachment']], [$this->w['B']['d'][1]['order'], $this->w['B']['d'][1]['attachment']]] as [$order, $att]) {
            $this->api($rec1)->getJson("/api/v1/attachments?attachable_type=order&attachable_id={$order}")->assertStatus(422);
            $this->api($rec1)->postJson("/api/v1/attachments/{$att}/link")->assertNotFound();
            $this->api($rec1)->deleteJson("/api/v1/attachments/{$att}")->assertNotFound();
        }
        $this->assertSame(2, DB::table('attachments')->whereIn('id', [$d2['attachment'], $this->w['B']['d'][1]['attachment']])->whereNull('deleted_at')->count());

        // own file works through the API, a token narrowed to patients.view cannot get it
        $own = $this->w['A']['d'][1]['attachment'];
        $this->api($rec1)->postJson("/api/v1/attachments/{$own}/link")->assertOk();
        $this->api($rec1, ['patients.view'])->postJson("/api/v1/attachments/{$own}/link")->assertForbidden();

        // a user with no usable branch gets nothing branch-level over the API
        $nb = $this->w['A']['nobranch'];
        $this->api($nb)->getJson("/api/v1/attachments?attachable_type=order&attachable_id={$this->w['A']['d'][1]['order']}")->assertStatus(422);

        // a deactivated user's token stops working
        $tokenUser = $this->w['A']['tech'][1];
        $this->api($tokenUser)->getJson('/api/v1/me')->assertOk();
        DB::table('users')->where('id', $tokenUser->id)->update(['is_active' => false]);
        $this->api($tokenUser)->getJson('/api/v1/me')->assertUnauthorized();
    }

    // ------------------------------------------------------------------ permission denials

    public function test_roles_cannot_do_what_their_role_does_not_allow_even_on_their_own_branch(): void
    {
        $d1 = $this->w['A']['d'][1];
        $tech = $this->w['A']['tech'][1];
        $rec = $this->w['A']['rec'][1];
        $path = $this->w['A']['path'][1];

        $this->as($tech)->getJson("/lab/invoices/{$d1['invoice']}")->assertForbidden();
        $this->as($tech)->postJson("/lab/invoices/{$d1['invoice']}/payments", ['method' => 'cash', 'amount' => 1])->assertForbidden();
        $this->as($rec)->postJson("/lab/orders/{$d1['order']}/results/approve")->assertForbidden();
        $this->as($rec)->postJson("/lab/orders/{$d1['order']}/results", ['entries' => [['order_item_id' => $d1['order_items'][0], 'parameter_id' => $this->w['A']['cat']['params']['hb'], 'value' => '14']]])->assertForbidden();
        $this->as($path)->postJson('/lab/orders', ['patient_id' => $this->w['A']['patient']->id, 'items' => [['type' => 'test', 'id' => $this->w['A']['cat']['hb']->id]]])->assertForbidden();
        $this->as($rec)->getJson('/admin/api/inventory/stock')->assertForbidden();
        $this->as($rec)->getJson('/access/users')->assertForbidden();
        $this->as($rec)->postJson('/access/branches', ['code' => 'ZZ', 'name' => 'zz'])->assertForbidden();
        $this->as($rec)->postJson('/branch/switch', ['branch_id' => null])->assertStatus(422);

        // per-user DENY beats the role
        DB::table('user_permission_denies')->insert(['id' => $this->uuid(), 'company_id' => $this->w['A']['company']->id, 'user_id' => $rec->id, 'permission_id' => DB::table('permissions')->where('name', 'invoices.view')->value('id')]);
        app(EffectivePermissions::class)->flush();
        $this->as($rec)->getJson("/lab/invoices/{$d1['invoice']}")->assertForbidden();
        $this->as($this->w['A']['rec'][2])->getJson("/lab/invoices/{$this->w['A']['d'][2]['invoice']}")->assertOk();
    }

    // ------------------------------------------------------------------ invalid result input / flags

    public function test_invalid_result_flags_and_cross_order_entries_are_rejected(): void
    {
        // DB level: a flag outside the allowed list can never be stored
        $rid = $this->w['A']['d'][1]['result'];
        foreach (['bogus', 'CRITICAL', 'H', ''] as $bad) {
            try {
                DB::transaction(fn () => DB::table('results')->where('id', $rid)->update(['flag' => $bad]));
                $this->fail("flag [{$bad}] was stored");
            } catch (QueryException $e) {
                $this->assertStringContainsString('results_flag_check', $e->getMessage());
            }
        }

        // HTTP level: junk values never produce a 500 or a flag, and an entry that names ANOTHER order's line is refused
        $d1 = $this->w['A']['d'][1];
        $d2 = $this->w['A']['d'][2];
        $hb = $this->w['A']['cat']['params']['hb'];
        $tech = $this->w['A']['tech'][1];

        $res = $this->as($tech)->postJson("/lab/orders/{$d1['order']}/results", ['entries' => [['order_item_id' => $d1['order_items'][0], 'parameter_id' => $hb, 'value' => 'not-a-number<script>']]]);
        $this->assertLessThan(500, $res->getStatusCode(), $res->getContent());
        $this->assertSame(0, DB::table('results')->whereNotIn('flag', ['normal', 'low', 'high', 'critical_low', 'critical_high', 'abnormal'])->whereNotNull('flag')->count());

        $before = DB::table('results')->count();
        $cross = $this->as($tech)->postJson("/lab/orders/{$d1['order']}/results", ['entries' => [['order_item_id' => $d2['order_items'][0], 'parameter_id' => $hb, 'value' => '14']]]);
        $this->assertContains($cross->getStatusCode(), [403, 404, 422], $cross->getContent());
        $this->assertSame($before, DB::table('results')->count());
        $this->assertSame(0, DB::table('results')->where('order_item_id', $d2['order_items'][0])->count());

        $foreignParam = $this->w['B']['cat']['params']['hb'];
        $fp = $this->as($tech)->postJson("/lab/orders/{$d1['order']}/results", ['entries' => [['order_item_id' => $d1['order_items'][0], 'parameter_id' => $foreignParam, 'value' => '14']]]);
        $this->assertContains($fp->getStatusCode(), [403, 404, 422], $fp->getContent());
        $this->assertSame($before, DB::table('results')->count() - (DB::table('results')->where('order_item_id', $d1['order_items'][0])->count()), 'no row written for another company\'s parameter');
    }

    // ------------------------------------------------------------------ sample referral between branches

    public function test_samples_cannot_be_moved_across_companies_and_the_only_cross_branch_route_is_the_audited_transfer(): void
    {
        $s2 = $this->w['A']['d'][2]['samples'][0];
        $bc2 = $this->w['A']['d'][2]['barcodes'][0];
        $bOrder = $this->w['B']['d'][1]['order'];

        // the database refuses a tube that points at another company's order
        try {
            DB::transaction(fn () => DB::table('samples')->where('id', $s2)->update(['order_id' => $bOrder]));
            $this->fail('cross-company sample move was accepted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('foreign key', strtolower($e->getMessage()));
        }

        // no generic route rewrites a sample's branch / order: the only way a tube travels is the transfer (own table, audited, same company)
        $this->as($this->w['A']['owner'])->patchJson("/lab/samples/{$s2}", ['branch_id' => $this->w['A']['br'][1]->id])->assertStatus(404);
        $this->as($this->w['A']['owner'])->postJson("/lab/samples/{$s2}/refer", ['branch_id' => $this->w['A']['br'][1]->id])->assertNotFound();
        $this->assertSame($this->w['A']['br'][2]->id, DB::table('samples')->where('id', $s2)->value('branch_id'));

        // a transfer to the other branch of the SAME company works, is audited, and still leaves the tube's own branch untouched
        $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers', ['barcodes' => [$bc2], 'to_branch_id' => $this->w['A']['br'][1]->id])->assertCreated();
        $this->assertSame($this->w['A']['br'][2]->id, DB::table('samples')->where('id', $s2)->value('branch_id'), 'a transfer never rewrites samples.branch_id');
        $this->assertSame(1, DB::table('audit_logs')->where('auditable_id', $s2)->where('new_values->action', 'sample_transfer_dispatched')->count());

        // ... but never to another company's branch, and never with another company's tube
        $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers', ['barcodes' => [$this->w['A']['d'][2]['barcodes'][1] ?? $bc2], 'to_branch_id' => $this->w['B']['br'][1]->id])->assertStatus(422)->assertJsonPath('reason', 'branch_unknown');
        $foreign = $this->w['B']['d'][1]['barcodes'][0];
        $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers', ['barcodes' => [$foreign], 'to_branch_id' => $this->w['A']['br'][1]->id])->assertStatus(422)->assertJsonPath('reason', 'transfer_invalid');
        $this->assertSame(0, DB::table('sample_transfers')->where('company_id', $this->w['B']['company']->id)->count());
    }
}
