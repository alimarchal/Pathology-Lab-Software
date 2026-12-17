<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_carries_the_baseline_headers(): void
    {
        $r = $this->get('/login')->assertOk();

        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $r->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $r->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $r->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $this->assertStringContainsString('geolocation=()', $r->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('microphone=()', $r->headers->get('Permissions-Policy'));
        $this->assertNull($r->headers->get('Strict-Transport-Security'), 'HSTS is for HTTPS production only');
        $this->assertNotNull($r->headers->get('X-Request-Id'));
    }

    public function test_csp_is_report_only_outside_production_with_a_nonce_matching_the_inline_script(): void
    {
        $r = $this->get('/login')->assertOk();
        $csp = $r->headers->get('Content-Security-Policy-Report-Only');

        $this->assertNull($r->headers->get('Content-Security-Policy'));
        $this->assertNotNull($csp);
        preg_match("/script-src 'self' 'nonce-([^']+)'/", $csp, $m);
        $this->assertNotEmpty($m[1] ?? null, 'script-src uses a nonce');
        $this->assertStringContainsString('nonce="'.$m[1].'"', $r->getContent(), 'the inline theme script and Vite tags carry the same nonce');
        $this->assertStringNotContainsString("'unsafe-inline'", $this->directive($csp, 'script-src'));
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        foreach (["object-src 'none'", "base-uri 'self'", "form-action 'self'", "frame-ancestors 'self'", 'report-uri /csp-report'] as $needle) {
            $this->assertStringContainsString($needle, $csp);
        }

        // a fresh nonce on every request
        $other = $this->get('/login')->headers->get('Content-Security-Policy-Report-Only');
        $this->assertNotSame($csp, $other);
    }

    public function test_csp_can_be_enforced_or_switched_off(): void
    {
        config(['access.security.csp_mode' => 'enforce']);
        $r = $this->get('/login');
        $this->assertNotNull($r->headers->get('Content-Security-Policy'));
        $this->assertNull($r->headers->get('Content-Security-Policy-Report-Only'));

        config(['access.security.csp_mode' => 'off']);
        $r = $this->get('/login');
        $this->assertNull($r->headers->get('Content-Security-Policy'));
        $this->assertNull($r->headers->get('Content-Security-Policy-Report-Only'));
        $r->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_s3_origins_are_allowed_for_direct_uploads_and_images(): void
    {
        config(['filesystems.disks.phi' => ['driver' => 's3', 'bucket' => 'lab', 'region' => 'eu-west-1', 'endpoint' => null],
            'access.security.extra_connect_src' => 'wss://ws.example.test']);
        $csp = $this->get('/login')->headers->get('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString('https://lab.s3.eu-west-1.amazonaws.com', $this->directive($csp, 'connect-src'));
        $this->assertStringContainsString('https://lab.s3.eu-west-1.amazonaws.com', $this->directive($csp, 'img-src'));
        $this->assertStringContainsString('wss://ws.example.test', $this->directive($csp, 'connect-src'));
    }

    public function test_hsts_only_on_https_when_enabled(): void
    {
        config(['access.security.hsts' => true]);

        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_api_responses_have_hardening_headers_and_are_not_cacheable(): void
    {
        $r = $this->getJson('/api/v1/ping')->assertOk();
        $r->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNull($r->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_csp_violation_reports_are_accepted_without_csrf_and_logged_without_urls(): void
    {
        Log::spy();
        $this->postJson('/csp-report', ['csp-report' => ['violated-directive' => 'script-src', 'blocked-uri' => 'https://evil.example/x.js?token=SECRET', 'document-uri' => 'https://lab.test/reports/ABC?pin=1']])->assertNoContent();

        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $ctx) => $m === 'csp_violation' && $ctx['blocked'] === 'https://evil.example' && ! str_contains(json_encode($ctx), 'SECRET') && ! str_contains(json_encode($ctx), 'pin'))->once();
    }

    private function directive(string $csp, string $name): string
    {
        foreach (explode(';', $csp) as $part) {
            if (str_starts_with(trim($part), $name.' ')) {
                return trim($part);
            }
        }

        return '';
    }
}
