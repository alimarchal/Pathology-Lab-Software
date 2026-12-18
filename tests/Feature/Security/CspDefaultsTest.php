<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Production serves an ENFORCED Content-Security-Policy on HTML pages; report-only exists only when someone asks for it. */
class CspDefaultsTest extends TestCase
{
    use RefreshDatabase;

    /** Evaluate config/access.php as the framework would for a given environment. */
    private function configuredMode(string $appEnv, ?string $labCspMode): string
    {
        $keep = [getenv('APP_ENV'), getenv('LAB_CSP_MODE')];
        $set = function (string $k, ?string $v): void {
            if ($v === null) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv("{$k}={$v}");
                $_ENV[$k] = $_SERVER[$k] = $v;
            }
        };
        $set('APP_ENV', $appEnv);
        $set('LAB_CSP_MODE', $labCspMode);
        try {
            return (require base_path('config/access.php'))['security']['csp_mode'];
        } finally {
            $set('APP_ENV', $keep[0] === false ? null : $keep[0]);
            $set('LAB_CSP_MODE', $keep[1] === false ? null : $keep[1]);
        }
    }

    public function test_production_defaults_to_enforce_even_when_the_env_line_is_empty_or_misspelled(): void
    {
        $this->assertSame('enforce', $this->configuredMode('production', null));
        $this->assertSame('enforce', $this->configuredMode('production', ''), '.env.example ships "LAB_CSP_MODE=" with no value');
        $this->assertSame('enforce', $this->configuredMode('production', 'enfroce'));
        $this->assertSame('enforce', $this->configuredMode('production', ' Enforce '));
    }

    public function test_report_only_only_when_explicitly_configured_in_production(): void
    {
        $this->assertSame('report-only', $this->configuredMode('production', 'report-only'));
        $this->assertSame('off', $this->configuredMode('production', 'off'));
        $this->assertSame('report-only', $this->configuredMode('local', null));
        $this->assertSame('enforce', $this->configuredMode('local', 'enforce'));
    }

    public function test_the_middleware_enforces_in_production_whatever_the_stored_value_is(): void
    {
        config(['app.env' => 'production', 'access.security.csp_mode' => '']);
        $r = $this->get('/login')->assertOk();
        $this->assertNotNull($r->headers->get('Content-Security-Policy'));
        $this->assertNull($r->headers->get('Content-Security-Policy-Report-Only'));
        $this->assertStringContainsString("'nonce-", (string) $r->headers->get('Content-Security-Policy'));
        $this->assertSame(1, preg_match('/nonce="([^"]+)"/', $r->getContent(), $n));
        $this->assertStringContainsString("'nonce-{$n[1]}'", (string) $r->headers->get('Content-Security-Policy'), 'the page nonce matches the enforced header');

        config(['access.security.csp_mode' => 'report-only']);
        $r = $this->get('/login');
        $this->assertNull($r->headers->get('Content-Security-Policy'));
        $this->assertNotNull($r->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_installer_portal_and_inertia_pages_carry_a_matching_nonce_when_enforced(): void
    {
        config(['access.security.csp_mode' => 'enforce']);
        foreach (['/login', '/book', '/portal/login', '/doctor/login'] as $url) {
            $r = $this->get($url);
            if ($r->getStatusCode() >= 400) {
                continue;
            }
            $csp = (string) $r->headers->get('Content-Security-Policy');
            $this->assertNotSame('', $csp, "{$url} has an enforced policy");
            if (preg_match('/nonce="([^"]+)"/', $r->getContent(), $n)) {
                $this->assertStringContainsString("'nonce-{$n[1]}'", $csp, "{$url} inline script nonce matches the header");
            }
        }
    }
}
