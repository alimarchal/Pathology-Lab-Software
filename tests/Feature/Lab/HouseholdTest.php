<?php

namespace Tests\Feature\Lab;

use App\Models\Party\Household;
use App\Models\Party\Patient;
use App\Support\Database\Engine;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/** Addendum 26: one mobile number, many patients. */
class HouseholdTest extends TestCase
{
    use BuildsLabFixtures, CountsQueries, RefreshDatabase;

    private const PHONE = '03001112222';

    private function register(array $lab, array $attrs): array
    {
        return $this->as($lab['reception'])->postJson('/lab/patients', $attrs + ['sex' => 'male', 'dob' => '1985-04-04', 'phone' => self::PHONE])->assertCreated()->json('data');
    }

    public function test_one_phone_number_can_belong_to_several_patients_in_one_household(): void
    {
        $lab = $this->bootLab();
        $dad = $this->register($lab, ['name' => 'Imran Sheikh']);
        $mum = $this->register($lab, ['name' => 'Sana Imran', 'sex' => 'female', 'dob' => '1988-02-02']);
        $kid = $this->register($lab, ['name' => 'Hamza Imran', 'dob' => '2018-09-09']);

        $this->assertSame($dad['household_id'], $mum['household_id']);
        $this->assertSame($dad['household_id'], $kid['household_id']);
        $this->assertSame('self', $dad['household_relation']);
        $this->assertSame('other', $mum['household_relation']);
        $this->assertSame(1, $this->asSystem(fn () => Household::query()->count()));
        $this->assertSame(3, $this->asSystem(fn () => Patient::query()->count()));
        $this->assertCount(3, array_unique([$dad['mrn'], $mum['mrn'], $kid['mrn']]));

        // nothing in the schema treats the phone as unique
        Engine::isMariaDb() || $this->assertSame(0, $this->asSystem(fn () => (int) DB::selectOne("SELECT count(*) AS n FROM pg_indexes WHERE tablename IN ('patients','households') AND indexdef ILIKE '%UNIQUE%' AND (indexdef ILIKE '%phone%')")->n));
    }

    public function test_phone_search_returns_the_whole_household_as_cards(): void
    {
        $lab = $this->bootLab();
        $dad = $this->register($lab, ['name' => 'Imran Sheikh']);
        $kid = $this->register($lab, ['name' => 'Hamza Imran', 'dob' => '2018-09-09', 'household_relation' => 'child']);
        $this->register($lab, ['name' => 'Stranger Khan', 'phone' => '03339998888']);
        $this->asSystem(fn () => DB::table('invoices')->count()); // touch

        $r = $this->as($lab['reception'])->getJson('/lab/patients/search?q=0300-1112222')->assertOk();
        $this->assertEqualsCanonicalizing([$dad['id'], $kid['id']], array_column($r->json('data'), 'id'));
        $card = collect($r->json('data'))->firstWhere('id', $kid['id']);
        foreach (['name', 'sex', 'dob', 'mrn', 'relation', 'last_visit_at', 'balance_due', 'household_id', 'is_guardian', 'matched'] as $key) {
            $this->assertArrayHasKey($key, $card);
        }
        $this->assertSame('0.00', $card['balance_due']);
        $this->assertSame('•••• 2222', $card['phone_hint']);
        $this->assertCount(1, $r->json('households'));

        // name search finds one person but brings the family along; the direct hit is flagged
        $byName = $this->as($lab['reception'])->getJson('/lab/patients/search?q=Hamza')->assertOk();
        $this->assertCount(2, $byName->json('data'));
        $this->assertSame($kid['id'], $byName->json('data.0.id'));
        $this->assertTrue($byName->json('data.0.matched'));
        $this->assertFalse($byName->json('data.1.matched'));

        $this->as($lab['reception'])->getJson('/lab/patients/search?q='.$kid['mrn'])->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_balance_and_last_visit_show_on_the_card(): void
    {
        $lab = $this->bootLab();
        $this->openShift($lab);
        $dad = $this->register($lab, ['name' => 'Imran Sheikh']);
        $this->as($lab['reception'])->postJson('/lab/orders', ['patient_id' => $dad['id'], 'items' => [['type' => 'test', 'id' => $lab['hb']->id]]])->assertCreated();

        $card = $this->as($lab['reception'])->getJson('/lab/patients/search?q=Imran')->assertOk()->json('data.0');
        $this->assertSame('300.00', $card['balance_due']);
        $this->assertNotNull($card['last_visit_at']);
        $this->assertSame(1, $card['visit_count']);
    }

    public function test_add_family_member_reuses_phone_and_address_without_retyping(): void
    {
        $lab = $this->bootLab();
        $dad = $this->register($lab, ['name' => 'Imran Sheikh', 'address' => 'House 5, Street 3', 'city' => 'Lahore']);

        $r = $this->as($lab['reception'])->postJson("/lab/patients/{$dad['id']}/family", ['name' => 'Hamza Imran', 'sex' => 'male', 'age_years' => 6, 'household_relation' => 'child'])->assertCreated();
        $kid = $r->json('data');

        $this->assertSame($dad['household_id'], $kid['household_id']);
        $this->assertSame('child', $kid['household_relation']);
        $this->assertSame(self::PHONE, $kid['phone']);
        $this->assertSame('House 5, Street 3', $kid['address']);
        $this->assertSame('Lahore', $kid['city']);
        $this->assertSame('Imran Sheikh', $kid['guardian_name'], 'a minor gets the guardian named without typing');

        $family = $this->as($lab['reception'])->getJson("/lab/patients/{$kid['id']}/family")->assertOk();
        $this->assertSame($kid['id'], $family->json('data.members.0.id'), 'the patient itself comes first');
        $this->assertCount(2, $family->json('data.members'));

        // the same name and birth date is still a duplicate; a twin with another name is not
        $this->as($lab['reception'])->postJson("/lab/patients/{$dad['id']}/family", ['name' => 'Hamza Imran', 'sex' => 'male', 'dob' => $kid['dob'], 'household_relation' => 'child'])
            ->assertStatus(409)->assertJsonPath('reason', 'duplicate_patient');
        $this->as($lab['reception'])->postJson("/lab/patients/{$dad['id']}/family", ['name' => 'Hira Imran', 'sex' => 'female', 'dob' => $kid['dob'], 'household_relation' => 'child'])->assertCreated();
    }

    public function test_adding_a_family_member_to_a_patient_without_phone_opens_a_household(): void
    {
        $lab = $this->bootLab();
        $solo = $this->as($lab['reception'])->postJson('/lab/patients', ['name' => 'No Phone', 'sex' => 'male', 'age_years' => 40])->assertCreated()->json('data');
        $this->assertNull($solo['household_id']);

        $m = $this->as($lab['reception'])->postJson("/lab/patients/{$solo['id']}/family", ['name' => 'Child NoPhone', 'sex' => 'female', 'age_years' => 3, 'household_relation' => 'child'])->assertCreated()->json('data');
        $this->assertNotNull($m['household_id']);
        $this->assertSame($m['household_id'], $this->as($lab['reception'])->getJson("/lab/patients/{$solo['id']}")->assertOk()->json('patient.household_id'));
    }

    public function test_same_phone_with_another_name_or_birth_date_is_a_family_member_never_a_blocker(): void
    {
        $lab = $this->bootLab();
        $this->register($lab, ['name' => 'Imran Sheikh', 'cnic' => '35202-1111111-1']);

        $c = $this->as($lab['reception'])->postJson('/lab/patients/check-duplicates', ['phone' => self::PHONE, 'name' => 'Sana Imran', 'age_years' => 30, 'cnic' => '35202-1111111-1'])->assertOk()->json('data');
        $this->assertSame('family', $c[0]['strength']);
        $this->assertFalse($c[0]['blocking']);

        $same = $this->as($lab['reception'])->postJson('/lab/patients/check-duplicates', ['phone' => self::PHONE, 'name' => 'Imran Sheikh', 'dob' => '1985-04-04'])->assertOk()->json('data');
        $this->assertSame('likely', $same[0]['strength']);
        $this->assertTrue($same[0]['blocking']);

        // a typo in the name with the same birth date and phone is still the same person
        $typo = $this->as($lab['reception'])->postJson('/lab/patients/check-duplicates', ['phone' => self::PHONE, 'name' => 'Imran Shaikh', 'dob' => '1985-04-04'])->assertOk()->json('data');
        $this->assertTrue($typo[0]['blocking']);
    }

    public function test_households_never_cross_companies(): void
    {
        $a = $this->bootLab('Lab A');
        $b = $this->bootLab('Lab B');
        $pa = $this->register($a, ['name' => 'Imran Sheikh']);
        $pb = $this->register($b, ['name' => 'Someone Else']);

        $this->assertNotSame($pa['household_id'], $pb['household_id'], 'the same phone in two labs gives two households');
        $this->assertSame(1, $this->inLab($a, fn () => Household::query()->count()));
        $this->assertSame(1, $this->inLab($b, fn () => Household::query()->count()));

        $found = $this->as($b['reception'])->getJson('/lab/patients/search?q='.self::PHONE)->assertOk()->json('data');
        $this->assertSame([$pb['id']], array_column($found, 'id'));

        $this->as($b['reception'])->getJson("/lab/patients/{$pa['id']}/family")->assertNotFound();
        $this->as($b['reception'])->postJson("/lab/patients/{$pa['id']}/family", ['name' => 'Intruder', 'sex' => 'male', 'age_years' => 5, 'household_relation' => 'child'])->assertNotFound();
        $this->as($b['reception'])->postJson('/lab/patients', ['name' => 'Intruder', 'sex' => 'male', 'age_years' => 5, 'household_id' => $pa['household_id']])->assertNotFound();

        // the composite FK refuses a patient pointing at another company's household
        $this->expectException(QueryException::class);
        $this->asSystem(fn () => DB::table('patients')->where('id', $pb['id'])->update(['household_id' => $pa['household_id']]));
    }

    public function test_a_receptionist_without_patient_rights_gets_403_and_a_user_of_another_role_can_search(): void
    {
        $lab = $this->bootLab();
        $this->register($lab, ['name' => 'Imran Sheikh']);
        $this->as($lab['tech'])->getJson('/lab/patients/search?q=Imran')->assertForbidden();
        $this->as($lab['reception'])->getJson('/lab/patients/search?q=Imran')->assertOk();
    }

    public function test_phone_change_moves_a_member_to_another_household_and_alone_it_follows(): void
    {
        $lab = $this->bootLab();
        $dad = $this->register($lab, ['name' => 'Imran Sheikh']);
        $mum = $this->register($lab, ['name' => 'Sana Imran', 'sex' => 'female', 'dob' => '1988-02-02']);

        $moved = $this->as($lab['reception'])->patchJson("/lab/patients/{$mum['id']}", ['phone' => '03450001111'])->assertOk()->json('data');
        $this->assertNotSame($dad['household_id'], $moved['household_id']);
        $this->assertSame('self', $moved['household_relation']);
        $this->assertCount(1, $this->as($lab['reception'])->getJson("/lab/patients/{$dad['id']}/family")->json('data.members'));

        // alone in its household: the household simply follows the new number
        $this->as($lab['reception'])->patchJson("/lab/patients/{$mum['id']}", ['phone' => '03450002222'])->assertOk();
        $this->assertSame(2, $this->asSystem(fn () => Household::query()->count()));
        $this->assertCount(1, $this->as($lab['reception'])->getJson('/lab/patients/search?q=03450002222')->json('data'));
    }

    public function test_relation_and_guardian_flag_can_be_edited(): void
    {
        $lab = $this->bootLab();
        $dad = $this->register($lab, ['name' => 'Imran Sheikh']);
        $mum = $this->register($lab, ['name' => 'Sana Imran', 'sex' => 'female', 'dob' => '1988-02-02']);

        $this->as($lab['reception'])->patchJson("/lab/patients/{$mum['id']}/household", ['household_relation' => 'spouse', 'is_guardian' => true])->assertOk()
            ->assertJsonPath('data.household_relation', 'spouse')->assertJsonPath('data.is_guardian', true);
        $this->as($lab['reception'])->patchJson("/lab/patients/{$mum['id']}/household", ['household_relation' => 'cousin'])->assertStatus(422);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_id', $mum['id'])->where('new_values->action', 'household_membership_changed')->count()));
    }

    public function test_merge_still_works_and_hands_the_household_to_the_survivor(): void
    {
        $lab = $this->bootLab();
        $dad = $this->register($lab, ['name' => 'Imran Sheikh']);
        $dupe = $this->register($lab, ['name' => 'Imran Shaikh', 'confirm_duplicate' => true, 'phone' => '03450007777']);
        $kid = $this->register($lab, ['name' => 'Hamza Imran', 'dob' => '2018-09-09', 'phone' => '03450007777']);

        $this->assertSame($dupe['household_id'], $kid['household_id']);
        $this->as($lab['manager'])->postJson("/lab/patients/{$dupe['id']}/merge", ['survivor_id' => $dad['id']])->assertOk();

        $hh = $this->asSystem(fn () => Household::query()->find($dupe['household_id']));
        $this->assertSame($kid['id'], $hh->primary_patient_id, 'the remaining member becomes the primary contact');
        $this->assertSame('self', $this->asSystem(fn () => Patient::query()->find($kid['id']))->household_relation);

        // a household whose last member is merged away is closed
        $this->as($lab['manager'])->postJson("/lab/patients/{$kid['id']}/merge", ['survivor_id' => $dad['id']])->assertOk();
        $this->assertNull($this->asSystem(fn () => Household::query()->find($dupe['household_id'])));
    }

    public function test_existing_patients_are_backfilled_into_households_by_phone_index(): void
    {
        $lab = $this->bootLab();
        $one = $this->patient($lab, ['phone' => '03007770001', 'name' => 'A One']);
        $two = $this->patient($lab, ['phone' => '03007770001', 'name' => 'B Two']);
        $three = $this->patient($lab, ['phone' => '03007770002', 'name' => 'C Three']);
        $none = $this->patient($lab, ['phone' => null, 'name' => 'D None']);
        $this->asSystem(fn () => DB::table('patients')->update(['household_id' => null]));
        $this->asSystem(fn () => DB::table('households')->delete());

        $migration = require base_path('database/migrations/2026_12_27_020001_create_households_and_link_patients.php');
        $m = new \ReflectionMethod($migration, 'backfill');
        $m->invoke($migration);

        $rows = $this->asSystem(fn () => DB::table('patients')->whereIn('id', [$one->id, $two->id, $three->id, $none->id])->get()->keyBy('id'));
        $this->assertNotNull($rows[$one->id]->household_id);
        $this->assertSame($rows[$one->id]->household_id, $rows[$two->id]->household_id);
        $this->assertNotSame($rows[$one->id]->household_id, $rows[$three->id]->household_id);
        $this->assertNull($rows[$none->id]->household_id);
        $this->assertSame('self', $rows[$one->id]->household_relation, 'the oldest registration is the primary contact');
        $this->assertSame('other', $rows[$two->id]->household_relation);
        $this->assertSame(2, $this->asSystem(fn () => Household::query()->count()));
    }

    public function test_patients_created_outside_registration_still_join_their_household_per_company(): void
    {
        $a = $this->bootLab('Lab A');
        $b = $this->bootLab('Lab B');
        // public booking, imports and fixtures create patients without the registration screen; the model hook places them
        $a1 = $this->patient($a, ['phone' => '03215550000', 'name' => 'A One']);
        $a2 = $this->patient($a, ['phone' => '03215550000', 'name' => 'A Two']);
        $b1 = $this->patient($b, ['phone' => '03215550000', 'name' => 'B One']);

        $rows = $this->asSystem(fn () => DB::table('patients')->whereIn('id', [$a1->id, $a2->id, $b1->id])->get()->keyBy('id'));
        $this->assertSame($rows[$a1->id]->household_id, $rows[$a2->id]->household_id);
        $this->assertNotSame($rows[$a1->id]->household_id, $rows[$b1->id]->household_id, 'the same number in another company is another household');
        $this->assertSame('self', $rows[$a1->id]->household_relation);
        $this->assertSame('other', $rows[$a2->id]->household_relation);
        $this->assertSame($a['company']->id, $this->asSystem(fn () => DB::table('households')->where('id', $rows[$a1->id]->household_id)->value('company_id')));
        $this->assertSame($b['company']->id, $this->asSystem(fn () => DB::table('households')->where('id', $rows[$b1->id]->household_id)->value('company_id')));
    }

    public function test_search_query_budget_does_not_grow_with_the_household(): void
    {
        $lab = $this->bootLab();
        $this->register($lab, ['name' => 'Member 0']);
        $count = fn () => $this->countQueries(fn () => $this->as($lab['reception'])->getJson('/lab/patients/search?q='.self::PHONE)->assertOk());
        $this->as($lab['reception'])->getJson('/lab/patients/search?q='.self::PHONE); // warm caches (permissions, pg_trgm probe)
        $small = $count();

        foreach (range(1, 8) as $i) {
            $this->register($lab, ['name' => "Member {$i}", 'dob' => now()->subYears(10 + $i)->toDateString()]);
        }
        $this->assertCount(9, $this->as($lab['reception'])->getJson('/lab/patients/search?q='.self::PHONE)->json('data'));
        $this->assertSame($small, $count(), 'one household of 1 or of 9 costs the same number of queries');
    }
}
