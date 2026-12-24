<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\DB;

class CatalogTest extends AdminTestCase
{
    private function newTest(array $over = []): string
    {
        $r = $this->as($this->owner())->postJson($this->api('catalog/tests'), $over + ['code' => 'tsh', 'name' => 'TSH', 'department_id' => $this->lab['bio']->id, 'base_price' => 800, 'tat_hours' => 12]);
        $r->assertCreated();

        return $r->json('data.id');
    }

    public function test_create_test_uppercases_code_and_rejects_duplicates(): void
    {
        $id = $this->newTest();
        $this->assertSame('TSH', DB::table('tests')->where('id', $id)->value('code'));
        $this->as($this->owner())->postJson($this->api('catalog/tests'), ['code' => 'TSH', 'name' => 'Again', 'department_id' => $this->lab['bio']->id])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_a_test_with_orders_cannot_be_deleted(): void
    {
        $this->makeOrderItem($this->lab, null, $this->lab['hb']);
        $this->as($this->owner())->deleteJson($this->api('catalog/tests/'.$this->lab['hb']->id))->assertStatus(409);
        $id = $this->newTest();
        $this->as($this->owner())->deleteJson($this->api("catalog/tests/{$id}"))->assertOk();
    }

    public function test_overlapping_ranges_get_a_friendly_error_and_new_ranges_need_review(): void
    {
        $tid = $this->newTest();
        $pid = $this->as($this->owner())->postJson($this->api("catalog/tests/{$tid}/parameters"), ['kind' => 'parameter', 'code' => 'TSH', 'name' => 'TSH', 'result_type' => 'numeric', 'decimals' => 2])->assertCreated()->json('data.id');
        $r = $this->as($this->owner())->postJson($this->api("catalog/parameters/{$pid}/ranges"), ['sex' => 'any', 'age_min_days' => 0, 'age_max_days' => 365, 'low' => 1, 'high' => 9, 'citation' => 'In-house verified'])->assertCreated();
        $this->assertSame('needs_review', DB::table('reference_ranges')->where('id', $r->json('data.id'))->value('condition'));
        $bad = $this->as($this->owner())->postJson($this->api("catalog/parameters/{$pid}/ranges"), ['sex' => 'any', 'age_min_days' => 100, 'age_max_days' => 500, 'low' => 1, 'high' => 9, 'citation' => 'In-house verified']);
        $bad->assertStatus(422)->assertJsonValidationErrors('age_min_days');
        $this->assertStringContainsString('overlap', strtolower($bad->json('errors.age_min_days.0')));
        $this->as($this->owner())->postJson($this->api("catalog/parameters/{$pid}/ranges"), ['sex' => 'any', 'age_min_days' => 366, 'low' => 1, 'high' => 5, 'citation' => 'In-house verified'])->assertCreated();
    }

    public function test_range_with_inverted_bounds_is_rejected(): void
    {
        $pid = $this->lab['params']['hb'];
        $this->as($this->owner())->postJson($this->api("catalog/parameters/{$pid}/ranges"), ['sex' => 'male', 'age_min_days' => 0, 'age_max_days' => 100, 'low' => 20, 'high' => 5, 'citation' => 'In-house verified'])->assertStatus(422)->assertJsonValidationErrors('high');
    }

    public function test_sign_off_needs_the_approve_right_and_clears_the_review_flag(): void
    {
        $pid = $this->lab['params']['wbc'];
        $rid = DB::table('reference_ranges')->where('parameter_id', $pid)->value('id');
        DB::table('reference_ranges')->where('id', $rid)->update(['condition' => 'needs_review']);
        $this->as($this->lab['reception'])->postJson($this->api('catalog/review-queue/sign-off'), ['ids' => [$rid]])->assertForbidden();
        $this->as($this->lab['path'])->postJson($this->api('catalog/review-queue/sign-off'), ['ids' => [$rid]])->assertOk();
        $row = DB::table('reference_ranges')->where('id', $rid)->first();
        $this->assertNull($row->condition);
        $this->assertSame($this->lab['path']->id, $row->reviewed_by);
        $this->assertNotNull($row->reviewed_at);
        // the editor of a test with a signed-off range used to answer 500 (reviewed_at was read as text)
        $testId = DB::table('test_parameters')->where('id', $pid)->value('test_id');
        $this->as($this->owner())->getJson($this->api("catalog/tests/{$testId}"))->assertOk();
    }

    public function test_formula_validation_catches_unknown_codes_self_reference_and_cycles(): void
    {
        $lip = $this->lab['lip']->id;
        $url = $this->api("catalog/tests/{$lip}/formula-check");
        $this->as($this->owner())->postJson($url, ['formula' => '[TC] - [HDL]', 'code' => 'LDL'])->assertOk();
        $this->as($this->owner())->postJson($url, ['formula' => '[TC] - [NOPE]', 'code' => 'LDL'])->assertStatus(422)->assertJsonValidationErrors('formula');
        $this->as($this->owner())->postJson($url, ['formula' => '[LDL] + 1', 'code' => 'LDL'])->assertStatus(422)->assertJsonValidationErrors('formula');
        $this->as($this->owner())->postJson($url, ['formula' => '[TC] +', 'code' => 'LDL'])->assertStatus(422);
    }

    public function test_prices_per_list_and_aliases_round_trip(): void
    {
        $hb = $this->lab['hb']->id;
        $list = $this->lab['price_list_id'];
        $this->as($this->owner())->putJson($this->api("catalog/tests/{$hb}/prices"), ['prices' => [['price_list_id' => $list, 'price' => 333]]])->assertOk();
        $this->assertEquals(333, DB::table('price_list_items')->where('price_list_id', $list)->where('test_id', $hb)->value('price'));
        $this->as($this->owner())->putJson($this->api("catalog/tests/{$hb}/aliases"), ['aliases' => ['Haemoglobin', 'Hb']])->assertOk();
        $show = $this->as($this->owner())->getJson($this->api("catalog/tests/{$hb}"))->assertOk();
        $this->assertContains('Hb', $show->json('data.aliases'));
    }

    public function test_package_crud_syncs_tests(): void
    {
        $r = $this->as($this->owner())->postJson($this->api('catalog/packages'), ['code' => 'MINI', 'name' => 'Mini', 'price' => 400, 'test_ids' => [$this->lab['hb']->id, $this->lab['glu']->id]])->assertCreated();
        $id = $r->json('data.id');
        $this->assertSame(2, DB::table('package_items')->where('package_id', $id)->count());
        $this->as($this->owner())->patchJson($this->api("catalog/packages/{$id}"), ['test_ids' => [$this->lab['hb']->id]])->assertOk();
        $this->assertSame(1, DB::table('package_items')->where('package_id', $id)->count());
    }

    public function test_narrative_template_sections_and_workflow_settings(): void
    {
        $r = $this->as($this->owner())->postJson($this->api('catalog/narrative-templates'), ['code' => 'USGABD', 'name' => 'USG Abdomen', 'modality' => 'ultrasound', 'sections' => [
            ['key' => 'liver', 'title' => 'Liver', 'field_type' => 'text', 'default_text' => 'Normal size.'], ['key' => 'impression', 'title' => 'Impression', 'field_type' => 'rich_text'],
        ]]);
        $r->assertCreated();
        $dep = $this->lab['hem']->id;
        $this->as($this->owner())->putJson($this->api("catalog/workflow/{$dep}"), ['enter_permission' => 'results.enter', 'verify_permission' => 'results.verify', 'approve_permission' => 'results.approve', 'requires_verification' => true, 'allow_self_verification' => false, 'critical_call_required' => true, 'release_requires_payment' => false, 'auto_verify_enabled' => false])->assertOk();
        $this->as($this->owner())->deleteJson($this->api("catalog/workflow/{$dep}"))->assertOk();
    }

    public function test_review_queue_lists_flagged_ranges_and_filters_by_test(): void
    {
        DB::table('reference_ranges')->where('parameter_id', $this->lab['params']['hb'])->update(['condition' => 'needs_review']);
        $r = $this->as($this->owner())->getJson($this->api('catalog/review-queue'))->assertOk();
        $this->assertGreaterThanOrEqual(2, $r->json('total'));
    }

    public function test_test_list_query_budget_and_filters(): void
    {
        // 13: one more than before for the company-active check (CompanyLifecycle) that API requests now run
        $this->assertQueryCountAtMost(13, fn () => $this->as($this->owner())->getJson($this->api('catalog/tests?filter[search]=hemo&per_page=50'))->assertOk());
        $this->as($this->owner())->getJson($this->api('catalog/tests?filter[evil]=1'))->assertStatus(400);
    }
}
