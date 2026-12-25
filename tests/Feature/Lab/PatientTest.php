<?php

namespace Tests\Feature\Lab;

use App\Models\Party\Patient;
use App\Support\Database\Engine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class PatientTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    public function test_registration_assigns_an_mrn_and_blocks_only_a_likely_duplicate_until_confirmed(): void
    {
        $lab = $this->bootLab();
        $body = ['name' => 'Ali Raza', 'sex' => 'male', 'dob' => '1990-01-02', 'phone' => '03001234567', 'cnic' => '35202-1234567-1'];

        $first = $this->as($lab['reception'])->postJson('/lab/patients', $body)->assertCreated()->json('data');
        $this->assertNotEmpty($first['mrn']);

        // same name + same birth date (+ same phone / CNIC): the same person, blocked until confirmed
        $dup = $this->as($lab['reception'])->postJson('/lab/patients', $body);
        $dup->assertStatus(409)->assertJsonPath('reason', 'duplicate_patient');
        $this->assertSame($first['id'], $dup->json('context.candidates.0.id'));
        $this->assertSame('likely', $dup->json('context.candidates.0.strength'));

        // another name and birth date on the same phone / guardian CNIC is a family member, never a blocker
        $this->as($lab['reception'])->postJson('/lab/patients', ['name' => 'Different Name', 'dob' => '2016-05-05'] + $body)->assertCreated();

        $this->as($lab['reception'])->postJson('/lab/patients', $body + ['confirm_duplicate' => true])->assertCreated();
        $this->assertSame(3, $this->asSystem(fn () => Patient::query()->count()));
        $this->assertSame(3, $this->asSystem(fn () => Patient::query()->distinct()->count('mrn')), 'every patient gets its own MRN');
    }

    public function test_phone_only_match_warns_but_does_not_block_a_family_member(): void
    {
        $lab = $this->bootLab();
        $this->as($lab['reception'])->postJson('/lab/patients', ['name' => 'Father One', 'sex' => 'male', 'dob' => '1960-01-01', 'phone' => '03111111111'])->assertCreated();
        $this->as($lab['reception'])->postJson('/lab/patients', ['name' => 'Son Two', 'sex' => 'male', 'dob' => '1990-03-03', 'phone' => '03111111111'])->assertCreated();

        $found = $this->as($lab['reception'])->postJson('/lab/patients/check-duplicates', ['phone' => '0311-1111111'])->assertOk()->json('data');
        $this->assertCount(2, $found);
    }

    public function test_search_by_name_phone_cnic_and_mrn(): void
    {
        $lab = $this->bootLab();
        $p = $this->as($lab['reception'])->postJson('/lab/patients', ['name' => 'Fatima Noor', 'sex' => 'female', 'age_years' => 28, 'phone' => '03219998888', 'cnic' => '3520212345678'])->assertCreated()->json('data');

        $this->as($lab['reception'])->getJson('/lab/patients/search?q=fatim')->assertOk()->assertJsonPath('data.0.id', $p['id']);
        Engine::isMariaDb() || $this->as($lab['reception'])->getJson('/lab/patients/search?q=Fatma Nor')->assertOk()->assertJsonPath('data.0.id', $p['id']); // trigram typo tolerance
        $this->as($lab['reception'])->getJson('/lab/patients/search?q=03219998888')->assertOk()->assertJsonPath('data.0.id', $p['id']);
        $this->as($lab['reception'])->getJson('/lab/patients/search?q=35202-1234567-8')->assertOk()->assertJsonPath('data.0.id', $p['id']);
        $this->as($lab['reception'])->getJson('/lab/patients/search?q='.$p['mrn'])->assertOk()->assertJsonPath('data.0.id', $p['id']);
        $this->as($lab['reception'])->getJson('/lab/patients/search?q=zzzzqq')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_index_filters_by_blind_index_and_ignores_unknown_filters(): void
    {
        $lab = $this->bootLab();
        $p = $this->as($lab['reception'])->postJson('/lab/patients', ['name' => 'Bilal Ahmed', 'sex' => 'male', 'dob' => '1985-05-05', 'phone' => '03455556666'])->assertCreated()->json('data');
        $this->as($lab['reception'])->postJson('/lab/patients', ['name' => 'Other Person', 'sex' => 'male', 'dob' => '1985-05-05', 'phone' => '03000000000'])->assertCreated();

        $r = $this->as($lab['reception'])->getJson('/lab/patients?filter[phone]=03455556666')->assertOk();
        $this->assertSame([$p['id']], collect($r->json('patients.data'))->pluck('id')->all());
        $this->assertArrayNotHasKey('phone', $r->json('patients.data.0'), 'the list never carries contact data');

        $this->as($lab['reception'])->getJson('/lab/patients?filter[password]=x')->assertStatus(400); // not in the allow-list
        $this->as($lab['reception'])->getJson('/lab/patients?sort=-name&filter[sex]=male')->assertOk();
    }

    public function test_merge_moves_history_and_soft_deletes_the_duplicate(): void
    {
        $lab = $this->bootLab();
        $keep = $this->patient($lab, ['name' => 'Keep Me']);
        $dupe = $this->patient($lab, ['name' => 'Keep Me Dup']);
        $order = $this->makeOrderItem($lab, $dupe)->order_id;

        $this->as($lab['reception'])->postJson("/lab/patients/{$dupe->id}/merge", ['survivor_id' => $keep->id])->assertForbidden(); // receptionist has no patients.merge
        $this->as($lab['manager'])->postJson("/lab/patients/{$dupe->id}/merge", ['survivor_id' => $keep->id])->assertOk();

        $this->assertSame($keep->id, $this->asSystem(fn () => \DB::table('orders')->where('id', $order)->value('patient_id')));
        $this->assertNotNull($this->asSystem(fn () => Patient::withTrashed()->find($dupe->id)->merged_into_id));
        $this->as($lab['manager'])->getJson("/lab/patients/{$keep->id}/timeline")->assertOk();
    }

    public function test_another_company_cannot_see_or_touch_the_patient(): void
    {
        $a = $this->bootLab('Lab A');
        $b = $this->bootLab('Lab B');
        $p = $this->patient($a);

        $this->as($b['reception'])->getJson("/lab/patients/{$p->id}")->assertNotFound();
        $this->as($b['reception'])->putJson("/lab/patients/{$p->id}", ['name' => 'Hacked'])->assertNotFound();
        $this->as($b['reception'])->getJson('/lab/patients/search?q='.urlencode(trim(substr($p->name, 0, 4))))->assertJsonCount(0, 'data');
    }

    public function test_permissions_gate_the_endpoints(): void
    {
        $lab = $this->bootLab();
        $phleb = $this->staff($lab, 'Phlebotomist');
        $this->as($phleb)->postJson('/lab/patients', ['name' => 'X Y', 'sex' => 'male', 'age_years' => 5])->assertForbidden();
        $this->as($lab['reception'])->getJson('/lab/patients')->assertOk();
    }
}
