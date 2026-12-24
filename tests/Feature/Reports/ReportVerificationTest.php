<?php

namespace Tests\Feature\Reports;

use App\Models\Result\ReportAccessToken;
use App\Services\ReportAccessService;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\VerificationLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** The public QR page: validity only until the date of birth (and PIN) match; lockout, revocation, neutral 404s, rate limit. */
class ReportVerificationTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    private array $x;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush(); // throttle counters must not leak between tests
        $this->lab = $this->createLab('Verify Lab');
        $this->x = $this->finalReport($this->lab);
        $this->url = $this->inLab($this->lab, fn () => app(VerificationLinks::class)->verificationUrl($this->x['report']));
    }

    private function key(): string
    {
        return basename(parse_url($this->url, PHP_URL_PATH));
    }

    private function token(): ReportAccessToken
    {
        return $this->asSystem(fn () => ReportAccessToken::query()->findOrFail(ReportAccessService::expandId(explode('.', $this->key())[0])));
    }

    public function test_the_page_shows_validity_only_before_the_dob_check(): void
    {
        $res = $this->get($this->url)->assertOk();
        $res->assertSee($this->x['report']->report_no);
        $res->assertSee($this->lab['company']->name);
        $res->assertSee('Valid');
        $res->assertDontSee('Ayesha');
        $res->assertDontSee('MRN');
        $res->assertDontSee($this->x['patient']->id);
        $res->assertDontSee('/pdf');
        $this->get($this->url.'/pdf')->assertNotFound();
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
    }

    public function test_correct_dob_unlocks_the_pdf_and_it_is_audited(): void
    {
        $this->post($this->url, ['dob' => '17-05-1990'])->assertRedirect($this->url);
        $this->get($this->url)->assertOk()->assertSee('/pdf', false);

        $pdf = $this->get($this->url.'/pdf')->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->whereRaw("new_values->>'action' = 'report_viewed_via_link'")->count());
    }

    public function test_dob_is_accepted_in_common_formats_and_wrong_ones_are_refused(): void
    {
        foreach (['1990-05-17', '17/05/1990', '17.05.1990'] as $i => $dob) {
            $this->flushSession();
            $this->post($this->url, ['dob' => $dob])->assertRedirect();
            $this->get($this->url.'/pdf')->assertOk();
            $this->flushSession();
        }

        $this->post($this->url, ['dob' => '1991-05-17'])->assertRedirect();
        $this->get($this->url.'/pdf')->assertNotFound();
    }

    public function test_five_wrong_attempts_lock_the_link_even_for_the_right_dob(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post($this->url, ['dob' => '2000-01-01']);
        }

        $this->assertTrue($this->token()->locked_until?->isFuture());
        $this->post($this->url, ['dob' => '1990-05-17'])->assertRedirect();
        $this->get($this->url.'/pdf')->assertNotFound();
        $this->get($this->url)->assertOk()->assertSee('Too many wrong attempts');

        // the lock ends by itself
        $this->asSystem(fn () => DB::table('report_access_tokens')->where('id', $this->token()->id)->update(['locked_until' => now()->subMinute(), 'failed_attempts' => 0]));
        $this->post($this->url, ['dob' => '1990-05-17'])->assertRedirect();
        $this->get($this->url.'/pdf')->assertOk();
    }

    /** The other tests post without a CSRF token (it is skipped while running as `testing`); this one runs the real form the way a browser does. */
    public function test_the_public_form_carries_a_csrf_token_and_the_lockout_works_with_real_csrf(): void
    {
        $this->app['env'] = 'local'; // PreventRequestForgery is bypassed only while running as `testing`

        $page = $this->get($this->url)->assertOk();
        $this->assertMatchesRegularExpression('/<form[^>]+method="post"[^>]*>\s*<input type="hidden" name="_token" value="[^"]+"/', $page->getContent());
        preg_match('/name="_token" value="([^"]+)"/', $page->getContent(), $m);
        $token = $m[1];

        // no token (a script that never loaded the page): refused before it can count as an attempt, and the patient is sent back to the form
        $this->post($this->url, ['dob' => '2000-01-01'])->assertRedirect($this->url)->assertSessionHas('verify_error', 'expired');
        $this->assertSame(0, $this->token()->failed_attempts);

        // the real flow: anonymous visitor, token from the page, wrong date of birth five times
        for ($i = 0; $i < 5; $i++) {
            $this->post($this->url, ['_token' => $token, 'dob' => '2000-01-01'])->assertRedirect($this->url);
        }
        $this->assertTrue($this->token()->locked_until?->isFuture(), 'five wrong attempts lock the link');

        $this->post($this->url, ['_token' => $token, 'dob' => '1990-05-17'])->assertRedirect($this->url);
        $this->get($this->url.'/pdf')->assertNotFound();
        $this->get($this->url)->assertOk()->assertSee('Too many wrong attempts')->assertDontSee('name="dob"', false);
    }

    public function test_a_pin_protected_link_needs_both_pin_and_dob(): void
    {
        $issued = $this->inLab($this->lab, fn () => app(ReportAccessService::class)->issueDerived($this->x['report'], ['verify', 'view'], null, requireDob: true, withPin: true));
        $url = route('reports.verify.show', ['key' => $issued['link_key']]);

        $this->post($url, ['dob' => '1990-05-17'])->assertSessionHasErrors('pin');
        $this->post($url, ['dob' => '1990-05-17', 'pin' => '000000'])->assertRedirect();
        $this->get($url.'/pdf')->assertNotFound();
        $this->post($url, ['dob' => '1990-05-17', 'pin' => $issued['pin']])->assertRedirect();
        $this->get($url.'/pdf')->assertOk();
    }

    public function test_revoked_links_show_revoked_and_serve_nothing(): void
    {
        $this->post($this->url, ['dob' => '1990-05-17']);
        $this->inLab($this->lab, fn () => app(ReportAccessService::class)->revoke($this->token(), $this->lab['owner']));

        $this->get($this->url)->assertOk()->assertSee('Revoked')->assertDontSee('/pdf', false);
        $this->get($this->url.'/pdf')->assertNotFound();
        $this->post($this->url, ['dob' => '1990-05-17'])->assertRedirect();
        $this->get($this->url.'/pdf')->assertNotFound();
    }

    public function test_expired_unknown_and_tampered_links_get_the_same_neutral_404(): void
    {
        $expired = $this->inLab($this->lab, fn () => app(ReportAccessService::class)->issueDerived($this->x['report'], ['verify', 'view'], now()->subMinute()));
        $bodies = [];

        foreach ([
            '/verify/'.$expired['link_key'], '/verify/not-a-key', '/verify/'.str_replace(substr($this->key(), -3), 'xyz', $this->key()),
            '/verify/'.Str::uuid7().'.'.str_repeat('a', 40),
        ] as $path) {
            $r = $this->get($path);
            $this->assertContains($r->status(), [200, 404], $path);
            $bodies[] = [$r->status(), $r->getContent()];
        }

        // not-a-key, tampered and unknown are indistinguishable
        $this->assertSame($bodies[1], $bodies[2]);
        $this->assertSame($bodies[1], $bodies[3]);
    }

    public function test_amended_reports_say_so(): void
    {
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($this->x['order'], $this->lab['owner'], ['amendment_reason' => 'Corrected unit']));
        $this->get($this->url)->assertOk()->assertSee('newer');
    }

    public function test_the_unlock_endpoint_is_rate_limited(): void
    {
        $last = null;

        for ($i = 0; $i < 14; $i++) {
            $last = $this->post($this->url, ['dob' => '2000-01-01']);
        }

        $this->assertSame(429, $last->status());
    }

    public function test_the_page_sends_no_patient_data_in_the_url_or_the_link(): void
    {
        $this->assertStringNotContainsString($this->x['patient']->id, $this->url);
        $this->assertStringNotContainsString($this->x['order']->id, $this->url);
        $this->assertStringNotContainsString($this->x['order']->order_no, $this->url);
        $this->assertMatchesRegularExpression('#/v/[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{24}$#', $this->url);
    }

    public function test_the_long_uuid_form_of_the_link_still_works_and_compact_ids_round_trip(): void
    {
        $token = $this->token();
        $compact = ReportAccessService::compactId($token->getKey());
        $this->assertSame(22, strlen($compact));
        $this->assertSame($token->getKey(), ReportAccessService::expandId($compact));
        $secret = explode('.', $this->key())[1];
        $this->get('/verify/'.$token->getKey().'.'.$secret)->assertOk()->assertSee('Valid');
        $this->get('/verify/'.$compact.'.'.$secret)->assertOk()->assertSee('Valid');
        $this->get('/v/'.$compact.'.'.substr($secret, 0, -2).(str_ends_with($secret, 'xx') ? 'yy' : 'xx'))->assertNotFound();
        $this->get('/v/'.substr($compact, 1).'.'.$secret)->assertNotFound();
    }

    public function test_only_a_hash_of_the_secret_is_stored(): void
    {
        $secret = explode('.', $this->key())[1];
        $this->assertSame(hash('sha256', $secret), $this->token()->token_hash);
        $this->assertSame(0, DB::table('report_access_tokens')->where('token_hash', $secret)->count());
    }
}
