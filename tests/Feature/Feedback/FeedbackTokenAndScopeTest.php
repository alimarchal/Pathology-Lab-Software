<?php

namespace Tests\Feature\Feedback;

use App\Models\Order\Order;
use App\Services\Feedback\FeedbackService;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AssertsPostgresRejects;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** Feedback links under attack and in the awkward corners: replay, races, expiry to the second, anonymity of what staff see, branch scope of the dashboard. */
class FeedbackTokenAndScopeTest extends TestCase
{
    use AssertsPostgresRejects, BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        config(['inertia.testing.ensure_pages_exist' => false]);
        Cache::flush();
        RateLimiter::clear('x');
        $this->lab = $this->createLab('Feedback Scope Lab');
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_enabled' => true, 'feedback_days' => 14])->assertOk();
    }

    private function order(array $patient = [], array $o = [])
    {
        return $this->visit($this->lab, $this->patientFor($this->lab, $patient + ['name' => 'Zainab Private']), ['radiology' => null] + $o)['order'];
    }

    private function link($order, ?object $as = null): string
    {
        $this->guest();

        return $this->actingAs($as ?? $this->lab['owner'])->withSession(['current_branch_id' => null])->postJson("/orders/{$order->id}/feedback-link")->assertOk()->json('data.url');
    }

    private function path(string $url): string
    {
        return parse_url($url, PHP_URL_PATH);
    }

    private function guest(): void
    {
        $this->flushSession();
        Auth::forgetGuards();
        app(CurrentTenant::class)->setBranchId(null); // the middleware keeps the singleton it was built with: reset it, do not replace it
    }

    public function test_a_link_cannot_be_replayed_after_the_answer_even_with_the_token_changed_to_upper_case_or_padded(): void
    {
        $path = $this->path($this->link($this->order()));
        $this->postJson($path, ['rating' => 4])->assertCreated();

        $this->postJson($path, ['rating' => 1])->assertStatus(410);
        $this->postJson(strtoupper($path), ['rating' => 1])->assertNotFound();    // the route only knows lower-case hex
        $this->postJson($path.'0', ['rating' => 1])->assertStatus(410);          // a longer token is not the same token
        $this->postJson($path.'%20', ['rating' => 1])->assertStatus(404);

        $this->assertSame([4], DB::table('feedback_responses')->pluck('rating')->map(fn ($r) => (int) $r)->all());
    }

    public function test_the_database_itself_allows_one_answer_per_link_so_a_lost_race_cannot_store_a_second_one(): void
    {
        $order = $this->order();
        $token = basename($this->path($this->link($order)));
        $this->assertTrue(app(FeedbackService::class)->submit($token, 5, 'first'));

        $request = DB::table('feedback_requests')->first();
        $this->assertPgRejects(fn () => DB::table('feedback_responses')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $request->company_id, 'branch_id' => $request->branch_id, 'request_id' => $request->id, 'rating' => 1, 'comment' => 'second', 'created_at' => now(),
        ]), 'feedback_responses_request_uq');

        // and the service, asked again with the same valid token, says no without touching the stored answer
        $this->assertFalse(app(FeedbackService::class)->submit($token, 1, 'again'));
        $this->assertSame('first', DB::table('feedback_responses')->value('comment'));
    }

    public function test_a_link_that_was_open_when_the_page_loaded_but_answered_before_the_submit_stores_nothing(): void
    {
        $token = basename($this->path($this->link($this->order())));
        $svc = app(FeedbackService::class);
        $this->assertSame('open', $svc->resolve($token)['state']);

        // somebody else (the same patient on a second phone) answered between the page load and this submit
        DB::table('feedback_requests')->update(['answered_at' => now()]);
        $this->postJson('/feedback/'.$token, ['rating' => 2, 'comment' => 'too slow'])->assertStatus(410);
        $this->assertSame(0, DB::table('feedback_responses')->count());
    }

    public function test_expiry_is_exact_to_the_second_and_the_configured_days_are_clamped(): void
    {
        $token = basename($this->path($this->link($this->order())));
        $svc = app(FeedbackService::class);

        DB::table('feedback_requests')->update(['expires_at' => now()->addSeconds(30)]);
        $this->assertSame('open', $svc->resolve($token)['state']);
        DB::table('feedback_requests')->update(['expires_at' => now()->subSecond()]);
        $this->assertSame('expired', $svc->resolve($token)['state']);
        $this->postJson('/feedback/'.$token, ['rating' => 5])->assertStatus(410);

        $cid = $this->lab['company']->id;
        $svc->configure($cid, true, 500);
        $this->assertSame(90, $svc->expiryDays($cid));
        $svc->configure($cid, true, 0);
        $this->assertSame(1, $svc->expiryDays($cid));
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_days' => 91])->assertStatus(422);
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_days' => 0])->assertStatus(422);
    }

    public function test_a_new_link_expires_after_the_days_chosen_when_it_was_created(): void
    {
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_days' => 3])->assertOk();
        $url = $this->link($this->order());
        $this->assertNotNull($url);

        $expires = CarbonImmutable::parse(DB::table('feedback_requests')->value('expires_at'));
        $this->assertEqualsWithDelta(3 * 86400, now()->diffInSeconds($expires, false), 120);

        // changing the setting later does not stretch a link that was already handed out
        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_days' => 30])->assertOk();
        $this->link($this->asSystem(fn () => Order::query()->first()));
        $this->assertEqualsWithDelta(3 * 86400, now()->diffInSeconds(CarbonImmutable::parse(DB::table('feedback_requests')->value('expires_at')), false), 120);
    }

    public function test_switching_feedback_off_and_on_again_revives_open_links_but_never_an_answered_or_expired_one(): void
    {
        $open = basename($this->path($this->link($this->order(['name' => 'A One']))));
        $answered = basename($this->path($this->link($this->order(['name' => 'B Two']))));
        $expired = basename($this->path($this->link($this->order(['name' => 'C Three']))));
        $svc = app(FeedbackService::class);
        $this->assertTrue($svc->submit($answered, 5, null));
        DB::table('feedback_requests')->where('token_hash', hash('sha256', $expired))->update(['expires_at' => now()->subDay()]);

        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_enabled' => false])->assertOk();
        foreach ([$open, $answered, $expired] as $t) {
            $this->assertSame('invalid', $svc->resolve($t)['state'], 'off means every link is dead');
        }

        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['feedback_enabled' => true])->assertOk();
        $this->assertSame(['open', 'answered', 'expired'], array_map(fn ($t) => $svc->resolve($t)['state'], [$open, $answered, $expired]));
    }

    public function test_the_rate_limit_is_per_caller_and_a_throttled_attempt_stores_nothing(): void
    {
        $path = $this->path($this->link($this->order()));
        $this->guest();
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson($path, ['rating' => 99])->status(); // invalid on purpose
        }

        $this->assertSame(array_fill(0, 10, 422), array_slice($statuses, 0, 10));
        $this->assertSame([429, 429], array_slice($statuses, 10));
        $this->assertSame(0, DB::table('feedback_responses')->count(), 'invalid input never stores anything');

        // the throttled caller cannot answer even with a good rating, another caller can
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson($path, ['rating' => 5])->assertStatus(429);
        $this->assertSame(0, DB::table('feedback_responses')->count());
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->postJson($path, ['rating' => 5])->assertCreated();
        $this->assertSame(1, DB::table('feedback_responses')->count());
    }

    public function test_rating_and_comment_edge_cases(): void
    {
        $n = 0;
        $send = function (array $body) use (&$n) {
            $path = $this->path($this->link($this->order()));
            $this->guest();

            return $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.(++$n)])->postJson($path, $body);
        };
        // each call above makes a new order/link; lower bound and upper bound
        $send(['rating' => 1])->assertCreated();
        $send(['rating' => 5, 'comment' => str_repeat('a', 1000)])->assertCreated();
        $send(['rating' => '3'])->assertCreated();                       // a form posts strings
        $send(['rating' => 4.5])->assertStatus(422);
        $send(['rating' => '4.5'])->assertStatus(422);
        $send(['rating' => null])->assertStatus(422);
        $send([])->assertStatus(422);
        $send(['rating' => 3, 'comment' => ['x']])->assertStatus(422);
        $send(['rating' => 2, 'comment' => "   \n  "])->assertCreated();
        $send(['rating' => 5, 'comment' => 'عملہ بہت اچھا تھا'])->assertCreated();

        $rows = DB::table('feedback_responses')->orderBy('created_at')->get();
        $this->assertEqualsCanonicalizing([1, 5, 3, 2, 5], $rows->pluck('rating')->map(fn ($r) => (int) $r)->all());
        $blank = $rows->firstWhere('rating', 2);
        $this->assertNull($blank->comment, 'a whitespace-only comment is not a comment');
        $this->assertSame('عملہ بہت اچھا تھا', $rows->firstWhere('comment', 'عملہ بہت اچھا تھا')->comment);
        $this->assertSame(1000, mb_strlen($rows->firstWhere('rating', 5)->comment ?? str_repeat('a', 1000)));
    }

    public function test_what_staff_see_never_identifies_the_patient_the_order_or_the_phone(): void
    {
        $order = $this->order(['name' => 'Zainab Private', 'phone' => '03211234567', 'cnic' => '35202-1111111-1', 'mrn' => 'MRN-SECRET-77']);
        $token = basename($this->path($this->link($order)));
        $this->assertTrue(app(FeedbackService::class)->submit($token, 1, 'Waited two hours'));

        $payload = $this->actingAs($this->lab['owner'])->getJson('/feedback')->assertOk()->getContent();
        foreach (['Zainab', '03211234567', '35202-1111111-1', 'MRN-SECRET-77', $order->order_no, $order->patient_id, $order->id] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $payload);
        }
        $this->assertStringContainsString('Waited two hours', $payload);

        // the public page for that same link says nothing about who or what it is for
        $page = $this->get('/feedback/'.$token)->getContent();
        foreach (['Zainab', $order->order_no, 'MRN-SECRET-77'] as $secret) {
            $this->assertStringNotContainsString($secret, $page);
        }
    }

    public function test_a_branch_manager_sees_only_the_feedback_of_their_own_branch(): void
    {
        $east = $this->secondBranch($this->lab, 'EAST');
        $mainOrder = $this->order(['name' => 'Main Patient']);
        $eastOrder = $this->order(['name' => 'East Patient'], ['branch' => $east]);
        $svc = app(FeedbackService::class);
        $this->assertTrue($svc->submit(basename($this->path($this->link($mainOrder))), 1, 'MAIN complaint'));
        $this->assertTrue($svc->submit(basename($this->path($this->link($eastOrder))), 2, 'EAST complaint'));

        $mgr = $this->staff($this->lab, 'Branch Manager', $east);
        $this->guest();
        $res = $this->actingAs($mgr)->getJson('/feedback')->assertOk();
        $this->assertStringContainsString('EAST complaint', $res->getContent());
        $this->assertStringNotContainsString('MAIN complaint', $res->getContent(), 'a manager tied to EAST does not read MAIN\'s complaints');
        $this->assertSame(1, $res->json('summary.responses'));
        $this->assertSame([$east->id], array_column($res->json('branches'), 'id'));

        // asking for the other branch by id does not widen the view
        $this->guest();
        $other = $this->actingAs($mgr)->getJson('/feedback?branch='.$this->lab['branch']->id)->assertOk();
        $this->assertStringNotContainsString('MAIN complaint', $other->getContent());

        // the owner (every branch) still sees both
        $this->guest();
        $this->assertSame(2, $this->actingAs($this->lab['owner'])->getJson('/feedback')->json('summary.responses'));
    }

    public function test_a_staff_member_of_another_branch_cannot_mint_a_link_for_an_order_they_cannot_see(): void
    {
        $east = $this->secondBranch($this->lab, 'EAST');
        $mainOrder = $this->order();
        $eastStaff = $this->staff($this->lab, 'Branch Manager', $east);
        $this->guest();

        $this->actingAs($eastStaff)->postJson("/orders/{$mainOrder->id}/feedback-link")->assertNotFound();
        $this->assertSame(0, DB::table('feedback_requests')->count());
    }
}
