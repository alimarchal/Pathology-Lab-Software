<?php

namespace Tests\Feature\Access;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

class BranchManagementTest extends AccessTestCase
{
    public function test_admin_opens_edits_and_closes_a_branch(): void
    {
        $lab = $this->createLab();
        $priceList = DB::table('price_lists')->insertGetId(['id' => Str::uuid7()->toString(), 'company_id' => $lab['company']->id, 'name' => 'Walk-in', 'kind' => 'walk_in', 'is_default' => true], 'id');
        $this->actingAs($lab['owner']);

        $id = $this->postJson('/access/branches', [
            'code' => 'north', 'name' => 'North Collection', 'city' => 'Lahore', 'address' => '12 Canal Rd', 'numbering_prefix' => 'nr', 'price_list_id' => $priceList,
        ])->assertCreated()->json('data.id');

        $branch = Branch::query()->findOrFail($id);
        $this->assertSame('NORTH', $branch->code);
        $this->assertSame('NR', $branch->numbering_prefix);
        $this->assertFalse($branch->is_main);
        $this->assertTrue($branch->is_active);

        $this->postJson('/access/branches', ['code' => 'NORTH', 'name' => 'Dup'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->patchJson("/access/branches/{$id}", ['name' => 'North Lab', 'phone' => '042-111'])->assertOk();
        $this->assertSame('North Lab', $branch->fresh()->name);

        // staff access
        $staff = $this->staff($lab, 'Technician');
        $this->putJson("/access/branches/{$id}/staff", ['user_ids' => [$staff->id]])->assertOk();
        $this->assertTrue(DB::table('branch_user')->where('branch_id', $id)->where('user_id', $staff->id)->exists());

        // a user whose default branch closes falls back to a remaining one
        DB::table('users')->where('id', $staff->id)->update(['default_branch_id' => $id]);
        $this->postJson("/access/branches/{$id}/close")->assertOk();
        $this->assertFalse($branch->fresh()->is_active);
        $this->assertNotNull($branch->fresh()->closed_at);
        $this->assertSame($lab['branch']->id, DB::table('users')->where('id', $staff->id)->value('default_branch_id'));

        $this->postJson("/access/branches/{$id}/reopen")->assertOk();
        $this->assertTrue($branch->fresh()->is_active);

        $audits = DB::table('audit_logs')->where('company_id', $lab['company']->id)->where('auditable_id', $id)->whereRaw("new_values->>'action' is not null")->get()->map(fn ($r) => json_decode($r->new_values)->action);
        $this->assertTrue($audits->contains('branch_created') && $audits->contains('branch_closed') && $audits->contains('branch_reopened'));
    }

    public function test_main_branch_cannot_be_closed_and_other_companies_prices_or_users_are_rejected(): void
    {
        $a = $this->createLab('A');
        $b = $this->createLab('B');
        $foreignList = DB::table('price_lists')->insertGetId(['id' => Str::uuid7()->toString(), 'company_id' => $b['company']->id, 'name' => 'B list', 'kind' => 'walk_in'], 'id');
        $this->actingAs($a['owner']);

        $this->postJson("/access/branches/{$a['branch']->id}/close")->assertStatus(422);
        $this->postJson('/access/branches', ['code' => 'X', 'name' => 'X', 'price_list_id' => $foreignList])->assertStatus(422)->assertJsonValidationErrors('price_list_id');
        $this->putJson("/access/branches/{$a['branch']->id}/staff", ['user_ids' => [$b['owner']->id]])->assertStatus(422);
        $this->postJson("/access/branches/{$b['branch']->id}/close")->assertNotFound();
        $this->patchJson("/access/branches/{$b['branch']->id}", ['name' => 'hacked'])->assertNotFound();
    }

    public function test_branch_branding_override_copies_the_company_profile_once(): void
    {
        $lab = $this->createLab();
        $this->actingAs($lab['owner']);
        $id = $this->postJson('/access/branches', ['code' => 'E', 'name' => 'East'])->json('data.id');

        $first = $this->postJson("/access/branches/{$id}/branding")->assertOk()->json('data.branding_profile_id');
        $again = $this->postJson("/access/branches/{$id}/branding")->assertOk()->json('data.branding_profile_id');
        $this->assertSame($first, $again);
        $this->assertSame($id, DB::table('branding_profiles')->where('id', $first)->value('branch_id'));
    }

    public function test_index_and_show_contracts(): void
    {
        $lab = $this->createLab();
        $this->actingAs($lab['owner'])->get('/access/branches')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Access/Branches/Index')->has('branches', 1)->has('branches.0', fn (Assert $b) => $b->where('is_main', true)->hasAll(['code', 'name', 'numbering_prefix', 'staff_count', 'branding_profile_id'])->etc())
            ->has('price_lists')->has('plan.branches.used'));
        $this->get("/access/branches/{$lab['branch']->id}")->assertInertia(fn (Assert $p) => $p->component('Access/Branches/Show')->has('branch')->has('staff')->has('users')->where('branding_override', null));

        // a manager without branches.manage can look but not change
        $manager = $this->staff($lab, 'Branch Manager');
        $this->signIn($manager)->getJson('/access/branches')->assertOk();
        $this->postJson('/access/branches', ['code' => 'Z', 'name' => 'Z'])->assertForbidden();
        $this->assertInstanceOf(User::class, $manager);
    }
}
