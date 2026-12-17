<?php

namespace Tests\Feature\MultiBranch;

use App\Models\Order\Order;
use App\Models\Rbac\Role;
use App\Services\Reports\ReportDataBuilder;
use App\Support\Rbac\DefaultRoles;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/** Branch-to-branch sample referral inside one company (addendum 21 point 5): lifecycle, visibility, permissions, audit, isolation. */
class SampleTransferTest extends TestCase
{
    use BuildsMultiBranchWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    private function send(string $k = 'A', int $from = 1, int $to = 2, array $extra = [], ?array $barcodes = null)
    {
        return $this->as($this->w[$k]['tech'][$from])->postJson('/lab/transfers', $extra + [
            'barcodes' => $barcodes ?? $this->w[$k]['d'][$from]['barcodes'], 'to_branch_id' => $this->w[$k]['br'][$to]->id, 'courier' => 'Rider 7', 'temperature_note' => '2-8 C', 'reason' => 'Special test',
        ]);
    }

    private function sampleBranch(string $id): string
    {
        return (string) DB::table('samples')->where('id', $id)->value('branch_id');
    }

    public function test_send_receive_lifecycle_keeps_the_order_and_invoice_at_the_ordering_branch(): void
    {
        $d = $this->w['A']['d'][1];
        $manifest = $this->send()->assertCreated()->json('data.manifest_no');
        $this->assertMatchesRegularExpression('/^TRF-\d\d-\d{5}$/', $manifest, 'manifest numbers come from number_sequences');
        $this->assertSame(count($d['barcodes']), DB::table('sample_transfers')->where('manifest_no', $manifest)->where('status', 'in_transit')->count());
        $this->assertSame(1, DB::table('number_sequences')->where('type', 'sample_transfer')->count());

        // nothing about the tubes changes: same branch, same barcode, same order, same invoice
        foreach ($d['samples'] as $i => $sid) {
            $this->assertSame($this->w['A']['br'][1]->id, $this->sampleBranch($sid));
            $this->assertSame($d['barcodes'][$i], DB::table('samples')->where('id', $sid)->value('barcode'));
        }
        $this->assertSame($this->w['A']['br'][1]->id, DB::table('orders')->where('id', $d['order'])->value('branch_id'));

        // the ordering branch cannot also receive / reject / re-collect a tube that is on the road
        $this->as($this->w['A']['tech'][1])->postJson("/lab/samples/{$d['samples'][0]}/receive")->assertStatus(409)->assertJsonPath('reason', 'sample_in_transfer');
        $this->as($this->w['A']['tech'][1])->postJson('/lab/samples/receive-bulk', ['barcodes' => [$d['barcodes'][0]]])->assertOk()->assertJsonPath('data.failed.0.reason', 'sample_in_transfer');

        // the processing branch sees tubes, order sheet and bench lines; the ordering branch's invoice and order list stay private to it
        $this->as($this->w['A']['tech'][2])->getJson("/lab/samples?filter[barcode]={$d['barcodes'][0]}")->assertOk()->assertJsonCount(1, 'samples.data');
        $this->as($this->w['A']['tech'][2])->getJson("/lab/orders/{$d['order']}/results")->assertOk();
        $wl = $this->as($this->w['A']['tech'][2])->getJson('/lab/worklist?filter[order_id]='.$d['order'])->assertOk()->json('items.data');
        $this->assertNotEmpty($wl);
        $this->assertTrue((bool) $wl[0]['referred_in']);
        $this->assertSame($this->w['A']['br'][1]->name, $wl[0]['ordering_branch']);
        $this->as($this->w['A']['tech'][2])->getJson("/lab/orders/{$d['order']}")->assertNotFound();
        $this->as($this->w['A']['rec'][2])->getJson("/lab/orders/{$d['order']}")->assertNotFound();
        $this->as($this->w['A']['tech'][2])->getJson("/lab/invoices/{$d['invoice']}")->assertNotFound();
        $this->assertNotContains($d['order'], collect($this->as($this->w['A']['rec'][2])->getJson('/lab/orders')->json('orders.data'))->pluck('id')->all());
        // the other company's processing branch never sees it
        $this->as($this->w['B']['tech'][2])->getJson("/lab/orders/{$d['order']}/results")->assertNotFound();

        // receive at branch 2 by scan (bulk)
        $r = $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers/receive', ['barcodes' => $d['barcodes'], 'condition_note' => 'cool, intact'])->assertOk();
        $this->assertSame($d['barcodes'], $r->json('data.received'));
        $this->assertSame([], $r->json('data.failed'));
        $this->assertSame(count($d['barcodes']), DB::table('samples')->whereIn('id', $d['samples'])->where('status', 'received')->count());
        $this->assertSame(0, DB::table('order_items')->where('order_id', $d['order'])->where('status', 'sample_collected')->count(), 'lines are in progress at the processing branch');
        $this->assertSame('cool, intact', DB::table('sample_transfers')->where('manifest_no', $manifest)->value('condition_note'));
        $this->assertSame($this->w['A']['tech'][2]->id, DB::table('samples')->where('id', $d['samples'][0])->value('received_by'));

        // a second scan is refused, not duplicated
        $again = $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers/receive', ['barcodes' => [$d['barcodes'][0]]])->assertOk();
        $this->assertSame('already_received', $again->json('data.failed.0.reason'));

        // results entered at the processing branch land on the ORDER of the ordering branch
        $item = DB::table('order_items')->where('order_id', $d['order'])->whereIn('test_id', [$this->w['A']['lab'][1]['hb']->id])->value('id');
        $this->as($this->w['A']['tech'][2])->postJson("/lab/orders/{$d['order']}/results", ['entries' => [['order_item_id' => $item, 'parameter_id' => $this->w['A']['cat']['params']['hb'], 'value' => '13.2']]])->assertOk();
        $this->assertSame('13.2', rtrim(rtrim((string) DB::table('results')->where('order_item_id', $item)->value('value_numeric'), '0'), '.'));
        $this->assertSame($this->w['A']['br'][1]->id, DB::table('orders')->where('id', $d['order'])->value('branch_id'));
        $this->as($this->w['A']['rec'][1])->getJson("/lab/orders/{$d['order']}")->assertOk();

        // the report keeps the ordering branch letterhead and says where it was processed
        $order = DB::table('orders')->where('id', $d['order'])->first();
        $data = $this->asSystem(fn () => app(ReportDataBuilder::class)->build(Order::withoutGlobalScopes()->findOrFail($order->id), ['include_unapproved' => true]));
        $this->assertSame($this->w['A']['br'][1]->name, $data['lab']['branch_name']);
        $this->assertSame($this->w['A']['br'][2]->name, $data['order']['processed_at']);

        // audit: every step wrote a row on the tube
        $actions = DB::table('audit_logs')->where('auditable_id', $d['samples'][0])->pluck('new_values')->map(fn ($v) => json_decode((string) $v, true)['action'] ?? null)->filter()->all();
        $this->assertContains('sample_transfer_dispatched', $actions);
        $this->assertContains('sample_transfer_received', $actions);
    }

    public function test_prepared_manifest_must_be_dispatched_before_it_can_be_received(): void
    {
        $d = $this->w['A']['d'][1];
        $m = $this->send(extra: ['send_now' => false])->assertCreated()->assertJsonPath('data.status', 'requested')->json('data.manifest_no');

        // a prepared (not yet sent) tube is invisible at the destination and cannot be received
        $r = $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers/receive', ['barcodes' => [$d['barcodes'][0]]])->assertOk();
        $this->assertSame('not_dispatched', $r->json('data.failed.0.reason'));
        $this->as($this->w['A']['tech'][2])->getJson("/lab/orders/{$d['order']}/results")->assertNotFound();

        $this->as($this->w['A']['tech'][2])->postJson("/lab/transfers/manifests/{$m}/dispatch")->assertStatus(403);
        $this->as($this->w['A']['tech'][1])->postJson("/lab/transfers/manifests/{$m}/dispatch", ['courier' => 'Van 3'])->assertOk()->assertJsonPath('data.count', count($d['barcodes']));
        $this->as($this->w['A']['tech'][1])->postJson("/lab/transfers/manifests/{$m}/dispatch")->assertStatus(409);
        $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers/receive', ['barcodes' => $d['barcodes']])->assertOk()->assertJsonCount(count($d['barcodes']), 'data.received');
    }

    public function test_cancel_by_sender_and_refusal_by_receiver_return_the_tube_and_allow_sending_again(): void
    {
        $d = $this->w['A']['d'][1];
        $this->send()->assertCreated();
        $tid = DB::table('sample_transfers')->orderBy('id')->value('id');

        // only the sending branch may cancel, only the receiving branch may refuse
        $this->as($this->w['A']['tech'][2])->postJson("/lab/transfers/{$tid}/cancel")->assertStatus(403);
        $this->as($this->w['A']['tech'][1])->postJson("/lab/transfers/{$tid}/reject", ['note' => 'leaking'])->assertStatus(403);
        $this->as($this->w['A']['tech'][2])->postJson("/lab/transfers/{$tid}/reject", [])->assertStatus(422);
        $this->as($this->w['A']['tech'][2])->postJson("/lab/transfers/{$tid}/reject", ['note' => 'tube leaked'])->assertOk();
        $this->assertSame('rejected', DB::table('sample_transfers')->where('id', $tid)->value('status'));
        $sid = (string) DB::table('sample_transfers')->where('id', $tid)->value('sample_id');
        $this->assertSame('collected', DB::table('samples')->where('id', $sid)->value('status'), 'a refused tube is still the sender\'s collected tube');
        $this->as($this->w['A']['tech'][2])->getJson("/lab/orders/{$d['order']}/results")->assertOk(); // other tube of the same order is still in transit here

        // the sender can send the refused tube again; a double cancel is a conflict
        $barcode = (string) DB::table('samples')->where('id', $sid)->value('barcode');
        $this->send(barcodes: [$barcode])->assertCreated();
        $new = DB::table('sample_transfers')->where('sample_id', $sid)->where('status', 'in_transit')->value('id');
        $this->as($this->w['A']['tech'][1])->postJson("/lab/transfers/{$new}/cancel")->assertOk();
        $this->as($this->w['A']['tech'][1])->postJson("/lab/transfers/{$new}/cancel")->assertStatus(409);
        $this->assertSame(0, DB::table('sample_transfers')->where('sample_id', $sid)->whereIn('status', ['requested', 'in_transit', 'received'])->count());
    }

    public function test_a_tube_cannot_be_on_two_manifests_or_sent_before_it_is_collected_or_to_its_own_branch(): void
    {
        $d = $this->w['A']['d'][1];
        $this->send()->assertCreated();
        $this->send()->assertStatus(422)->assertJsonPath('reason', 'transfer_invalid')->assertJsonPath('context.failed.0.reason', 'already_in_transfer');

        $this->send(from: 1, to: 1, barcodes: [$this->w['A']['d'][1]['barcodes'][0]])->assertStatus(422);
        $this->asSystem(fn () => DB::table('samples')->where('id', $this->w['A']['d'][2]['samples'][0])->update(['status' => 'pending', 'collected_at' => null, 'collected_by' => null]));
        $this->send(from: 2, to: 1)->assertStatus(422)->assertJsonPath('context.failed.0.reason', 'not_collected');

        // the database refuses two live transfers for one tube and a transfer to the same branch
        $this->expectException(QueryException::class);
        DB::transaction(function () {
            $t = (array) DB::table('sample_transfers')->first();
            DB::table('sample_transfers')->insert(['id' => $this->uuid()] + array_diff_key($t, ['id' => 1]));
        });
    }

    public function test_permissions_default_roles_and_branch_visibility(): void
    {
        $d = $this->w['A']['d'][1];

        // reception has neither permission; the lab technician and the owner have both
        $this->as($this->w['A']['rec'][1])->postJson('/lab/transfers', ['barcodes' => $d['barcodes'], 'to_branch_id' => $this->w['A']['br'][2]->id])->assertForbidden();
        $this->as($this->w['A']['rec'][1])->getJson('/lab/transfers')->assertForbidden();
        $this->as($this->w['A']['rec'][1])->get('/samples/transfers')->assertForbidden();
        $this->send()->assertCreated();
        $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers', ['barcodes' => $d['barcodes'], 'to_branch_id' => $this->w['A']['br'][1]->id])->assertStatus(422); // not their branch's tubes

        // a sender-only user cannot receive
        $this->asSystem(function () {
            app(PermissionRegistrar::class)->setPermissionsTeamId($this->w['A']['company']->id);
            $r = Role::findOrCreate('Courier Desk', PermissionCatalog::GUARD);
            $r->syncPermissions(['samples.view', 'samples.transfer']);
            $this->w['A']['tech'][2]->syncRoles(['Courier Desk']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        });
        $this->as($this->w['A']['tech'][2]->fresh())->postJson('/lab/transfers/receive', ['barcodes' => $d['barcodes']])->assertForbidden();

        // each branch sees only transfers to/from itself; the other company sees none
        $this->assertCount(count($d['barcodes']), $this->as($this->w['A']['tech'][1])->getJson('/lab/transfers')->json('transfers.data'));
        $this->assertCount(0, $this->as($this->w['B']['tech'][1])->getJson('/lab/transfers')->json('transfers.data'));
        $this->assertCount(0, $this->as($this->w['B']['tech'][2])->getJson('/lab/transfers')->json('transfers.data'));
        $this->assertSame(['in_transit'], collect($this->as($this->w['A']['tech'][1])->getJson('/lab/transfers?filter[direction]=out')->json('transfers.data'))->pluck('status')->unique()->all());
        $this->as($this->w['B']['owner'])->getJson('/lab/transfers/manifests/'.DB::table('sample_transfers')->value('manifest_no'))->assertNotFound();
        $this->as($this->w['B']['owner'])->get('/lab/transfers/manifests/'.DB::table('sample_transfers')->value('manifest_no').'/pdf')->assertNotFound();

        $lookup = fn (string $code) => $this->as($this->w['A']['tech'][1])->postJson('/lab/transfers/lookup', ['barcode' => $code]);
        $lookup('ZZZ-000000')->assertOk()->assertJsonPath('data.send_block', 'not_found');
        $lookup($d['barcodes'][0])->assertOk()->assertJsonPath('data.send_block', 'already_in_transfer')->assertJsonPath('data.transfer.status', 'in_transit');
        $this->assertSame('A.Z.', $lookup($d['barcodes'][0])->json('data.patient'));
        $this->as($this->w['A']['rec'][1])->postJson('/lab/transfers/lookup', ['barcode' => $d['barcodes'][0]])->assertForbidden();
        $this->as($this->w['A']['tech'][1])->postJson('/lab/transfers/lookup', ['barcode' => 'bad barcode!'])->assertStatus(422);
        // a tube of the other branch is not "yours" to send, and another company's tube does not exist for us (barcodes are unique per company only)
        $this->as($this->w['A']['tech'][1])->postJson('/lab/transfers/lookup', ['barcode' => $this->w['A']['d'][2]['barcodes'][0]])->assertOk()->assertJsonPath('data.send_block', 'not_found');

        // the list never exposes a full patient name
        $row = $this->as($this->w['A']['tech'][1])->getJson('/lab/transfers')->json('transfers.data.0');
        $this->assertArrayNotHasKey('patient_name', $row);
        $this->assertMatchesRegularExpression('/^([A-Z]\.)+$/u', $row['patient']);

        // default roles: transfer permissions land where the work happens, Branch Manager lost view_all, Owner kept it
        $roles = PermissionCatalog::defaultRoles();
        $this->assertContains('samples.transfer', $roles['Phlebotomist']);
        $this->assertContains('samples.receive_transfer', $roles['Technician']);
        $this->assertNotContains('samples.transfer', $roles['Receptionist']);
        $this->assertNotContains('branches.view_all', $roles['Branch Manager']);
        $this->assertContains('branches.view_all', $roles['Owner']);
        $this->assertContains('accounting.reports', $roles['Accountant']);
    }

    public function test_a_closed_branch_cannot_receive_and_cannot_be_chosen_as_destination(): void
    {
        $d = $this->w['A']['d'][1];
        $this->send()->assertCreated();
        $this->asSystem(fn () => DB::table('branches')->where('id', $this->w['A']['br'][2]->id)->update(['is_active' => false, 'closed_at' => now()]));

        $r = $this->as($this->w['A']['owner'])->postJson('/lab/transfers/receive', ['barcodes' => $d['barcodes']])->assertOk();
        $this->assertSame([], $r->json('data.received'), 'a closed branch receives nothing');
        $this->assertSame(count($d['barcodes']), DB::table('sample_transfers')->where('status', 'in_transit')->count());
        $this->as($this->w['A']['tech'][1])->postJson('/lab/transfers/manifests/'.DB::table('sample_transfers')->value('manifest_no').'/cancel')->assertOk();

        $this->send()->assertStatus(422)->assertJsonPath('reason', 'branch_closed');
    }

    public function test_manifest_pdf_lists_barcodes_with_initials_only(): void
    {
        $d = $this->w['A']['d'][1];
        $m = $this->send()->assertCreated()->json('data.manifest_no');

        $json = $this->as($this->w['A']['tech'][1])->getJson("/lab/transfers/manifests/{$m}")->assertOk()->json('data');
        $this->assertSame('A.Z.', $json['items'][0]['initials'], 'patient "Aaliyah Zorrin" prints as initials');
        $this->assertStringNotContainsString('Zorrin', json_encode($json));
        $this->assertEqualsCanonicalizing($d['barcodes'], array_column($json['items'], 'barcode'));

        $pdf = $this->as($this->w['A']['tech'][2])->get("/lab/transfers/manifests/{$m}/pdf")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'transfer_manifest_printed')->count());
    }

    public function test_default_role_upgrade_removes_view_all_only_from_untouched_branch_manager_roles(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $mk = function (string $k, array $perms) use ($registrar) {
            return $this->asSystem(function () use ($k, $perms, $registrar) {
                $registrar->setPermissionsTeamId($this->w[$k]['company']->id);
                $role = Role::query()->where('company_id', $this->w[$k]['company']->id)->where('name', 'Branch Manager')->firstOrFail();
                $role->syncPermissions($perms);
                $registrar->forgetCachedPermissions();

                return $role;
            });
        };
        $default = PermissionCatalog::defaultRoles()['Branch Manager'];
        $legacy = array_values(array_diff([...$default, 'branches.view_all'], PermissionCatalog::INTRODUCED)); // what an old install holds
        $mk('A', $legacy);                                                       // untouched legacy default
        $mk('B', [...$legacy, 'tests.delete', 'roles.manage']);                  // edited by the company admin

        $this->asSystem(fn () => DefaultRoles::upgradeRetired());

        $names = fn (string $k) => DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->join('roles as r', 'r.id', '=', 'rp.role_id')
            ->where('r.company_id', $this->w[$k]['company']->id)->where('r.name', 'Branch Manager')->pluck('p.name')->all();
        $this->assertNotContains('branches.view_all', $names('A'));
        $this->assertContains('samples.transfer', $names('A'), 'an upgraded role gets the new transfer permissions');
        $this->assertContains('branches.view_all', $names('B'), 'a customised role keeps exactly what its admin chose');
        $this->assertContains('roles.manage', $names('B'));
        $this->assertNotContains('samples.transfer', $names('B'));

        // the Owner role and a re-run of provision keep their meaning
        $this->assertContains('branches.view_all', DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->join('roles as r', 'r.id', '=', 'rp.role_id')
            ->where('r.company_id', $this->w['A']['company']->id)->where('r.name', 'Owner')->pluck('p.name')->all());
        $this->asSystem(fn () => DefaultRoles::provision($this->w['B']['company']->id));
        $this->assertContains('branches.view_all', $names('B'), 'provision never strips a customised Branch Manager');
    }
}
