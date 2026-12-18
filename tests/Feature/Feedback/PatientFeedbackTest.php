<?php

namespace Tests\Feature\Feedback;

use App\Services\Feedback\FeedbackService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** Patient feedback: off by default, unguessable one-use expiring link, anonymous answers, permission-gated staff dashboard. */
class PatientFeedbackTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        config(['inertia.testing.ensure_pages_exist' => false]);
        Cache::flush();
        $this->lab = $this->createLab('Feedback Lab');
    }

    private function order(?array $lab = null)
    {
        $lab ??= $this->lab;

        return $this->visit($lab, $this->patientFor($lab, ['name' => 'Anon Patient']), ['radiology' => null])['order'];
    }

    private function enable(int $days = 14): void
    {
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_enabled' => true, 'feedback_days' => $days])->assertOk();
    }

    private function link($order): string
    {
        return $this->actingAs($this->lab['owner'])->postJson("/orders/{$order->id}/feedback-link")->assertOk()->json('data.url');
    }

    private function path(string $url): string
    {
        return parse_url($url, PHP_URL_PATH);
    }

    public function test_it_is_off_by_default(): void
    {
        $o = $this->order();
        $this->actingAs($this->lab['owner'])->postJson("/orders/{$o->id}/feedback-link")->assertStatus(409);
        $this->assertSame(0, DB::table('feedback_requests')->count());
    }

    public function test_one_answer_per_link_and_the_second_try_is_refused(): void
    {
        $this->enable();
        $path = $this->path($this->link($this->order()));
        $this->get($path)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->postJson($path, ['rating' => 5, 'comment' => 'Quick and kind staff'])->assertCreated();
        $this->postJson($path, ['rating' => 1, 'comment' => 'again'])->assertStatus(410);

        $this->assertSame(1, DB::table('feedback_responses')->count());
        $this->assertSame(5, (int) DB::table('feedback_responses')->value('rating'));
        $this->assertSame('answered', $this->get($path)->viewData('page')['props']['state']);
    }

    public function test_ask_twice_gets_the_same_link_and_the_response_row_carries_no_patient_data(): void
    {
        $this->enable();
        $o = $this->order();
        $this->assertSame($this->link($o), $this->link($o));
        $this->assertSame(1, DB::table('feedback_requests')->count());
        $cols = collect(DB::select("SELECT column_name FROM information_schema.columns WHERE table_name = 'feedback_responses'"))->pluck('column_name')->all();
        $this->assertEmpty(array_intersect($cols, ['patient_id', 'order_id', 'user_id', 'ip', 'ip_address']));
    }

    public function test_forged_malformed_and_unknown_tokens_are_refused_without_a_hint(): void
    {
        $this->enable();
        $good = basename($this->path($this->link($this->order())));
        [$id, $mac] = explode('.', $good);

        foreach ([$id.'.'.str_repeat('0', 40), '00000000-0000-7000-8000-000000000000.'.$mac, $id.'.'.strrev($mac), str_repeat('a', 77)] as $bad) {
            $this->postJson('/feedback/'.$bad, ['rating' => 5])->assertStatus(410);
            $this->assertSame('invalid', $this->get('/feedback/'.$bad)->viewData('page')['props']['state']);
        }

        $this->postJson('/feedback/not-a-token', ['rating' => 5])->assertNotFound();
        $this->assertSame(0, DB::table('feedback_responses')->count());
    }

    public function test_an_expired_link_stores_nothing(): void
    {
        $this->enable(1);
        $path = $this->path($this->link($this->order()));
        DB::table('feedback_requests')->update(['expires_at' => now()->subMinute()]);

        $this->postJson($path, ['rating' => 4])->assertStatus(410);
        $this->assertSame('expired', $this->get($path)->viewData('page')['props']['state']);
        $this->assertSame(0, DB::table('feedback_responses')->count());
    }

    public function test_input_is_validated_and_the_comment_is_stripped_of_markup(): void
    {
        $this->enable();
        $path = $this->path($this->link($this->order()));
        $this->postJson($path, ['rating' => 6])->assertStatus(422);
        $this->postJson($path, ['rating' => 0])->assertStatus(422);
        $this->postJson($path, ['rating' => 'x'])->assertStatus(422);
        $this->postJson($path, ['rating' => 3, 'comment' => str_repeat('a', 1001)])->assertStatus(422);
        $this->postJson($path, ['rating' => 2, 'comment' => '<script>alert(1)</script>Slow'])->assertCreated();
        $this->assertSame('alert(1)Slow', DB::table('feedback_responses')->value('comment'));
    }

    public function test_the_link_stops_working_when_the_lab_switches_feedback_off(): void
    {
        $this->enable();
        $path = $this->path($this->link($this->order()));
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_enabled' => false])->assertOk();
        $this->postJson($path, ['rating' => 5])->assertStatus(410);
    }

    public function test_the_public_endpoint_is_rate_limited(): void
    {
        $this->enable();
        $path = $this->path($this->link($this->order()));
        $codes = [];

        for ($i = 0; $i < 14; $i++) {
            $codes[] = $this->postJson($path, ['rating' => 9])->status();
        }

        $this->assertContains(429, $codes);
    }

    public function test_dashboard_numbers_low_scores_and_permissions(): void
    {
        $this->enable();
        $svc = app(FeedbackService::class);

        foreach ([5, 4, 5, 2, 1] as $i => $rating) {
            $token = basename($this->path($this->link($this->order())));
            $this->assertTrue($svc->submit($token, $rating, $rating <= 2 ? "Long wait {$i}" : null));
        }

        $res = $this->actingAs($this->lab['owner'])->getJson('/feedback')->assertOk();
        $this->assertEquals(3.4, $res->json('summary.average'));
        $this->assertSame(5, $res->json('summary.responses'));
        $this->assertSame([1, 1, 0, 1, 2], $res->json('summary.distribution'));
        $this->assertCount(2, $res->json('summary.low'));
        $this->assertSame(100.0, (float) $res->json('summary.response_rate'));
        $this->assertStringNotContainsString('Anon Patient', $res->getContent());

        $receptionist = $this->staff($this->lab, 'Receptionist');
        $this->guestSwitch();
        $this->actingAs($receptionist)->getJson('/feedback')->assertStatus(403);
        $this->actingAs($receptionist)->postJson('/orders/'.$this->order()->id.'/feedback-link')->assertStatus(403);
    }

    public function test_another_labs_order_cannot_be_linked_and_numbers_do_not_cross_companies(): void
    {
        $this->enable();
        $other = $this->createLab('Other Feedback Lab');
        $theirs = $this->order($other);
        $this->actingAs($this->lab['owner'])->postJson("/orders/{$theirs->id}/feedback-link")->assertNotFound();

        $this->path($this->link($this->order()));
        $this->guestSwitch();
        $res = $this->actingAs($other['owner'])->getJson('/feedback');
        $this->assertContains($res->status(), [200, 403, 401]);

        if ($res->status() === 200) {
            $this->assertSame(0, $res->json('summary.asked'));
        }
    }

    public function test_settings_page_requires_settings_update_and_smart_page_needs_the_review_confirmation(): void
    {
        $reception = $this->staff($this->lab, 'Receptionist');
        $this->actingAs($reception)->putJson('/settings/report-extras', ['range_bar' => true])->assertStatus(403);

        $this->guestSwitch();
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['smart_page' => true])->assertStatus(422);
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['smart_page' => true, 'glossary_reviewed' => true])->assertOk()->assertJsonPath('data.smart_page', true);
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['range_bar' => true, 'trend_chart' => true])->assertOk();
        $this->assertTrue(DB::table('audit_logs')->where('event', 'custom')->whereRaw("new_values->>'action' = 'report_extras_changed'")->exists(), 'the change is audited');

        $fresh = $this->createLab('Untouched Lab');
        $this->guestSwitch();
        $this->assertSame(['range_bar' => false, 'trend_chart' => false, 'smart_page' => false], collect($this->actingAs($fresh['owner'])->getJson('/settings/report-extras')->assertOk()->json())->only(['range_bar', 'trend_chart', 'smart_page'])->all(), 'defaults are all off and another company\'s settings do not leak');
    }

    private function guestSwitch(): void
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);
    }

    public function test_vitals_are_validated_scoped_and_permissioned(): void
    {
        $p = $this->patientFor($this->lab);
        $this->actingAs($this->lab['owner'])->postJson("/patients/{$p->id}/vitals", ['height_cm' => 171, 'weight_kg' => 70])->assertCreated();
        $this->actingAs($this->lab['owner'])->postJson("/patients/{$p->id}/vitals", [])->assertStatus(422);
        $this->actingAs($this->lab['owner'])->postJson("/patients/{$p->id}/vitals", ['height_cm' => 900])->assertStatus(422);
        $this->actingAs($this->lab['owner'])->postJson("/patients/{$p->id}/vitals", ['weight_kg' => -5])->assertStatus(422);
        $this->actingAs($this->lab['owner'])->getJson("/patients/{$p->id}/vitals")->assertOk()->assertJsonCount(1, 'data');

        $other = $this->createLab('Vitals Rival');
        $this->guestSwitch();
        $this->actingAs($other['owner'])->getJson("/patients/{$p->id}/vitals")->assertNotFound();
        $this->actingAs($other['owner'])->postJson("/patients/{$p->id}/vitals", ['height_cm' => 150])->assertNotFound();
    }
}
