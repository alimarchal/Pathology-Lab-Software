<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Fails the build when a state-changing browser route is added without CSRF protection, or the CSRF exception list grows. */
class CsrfCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_state_changing_web_route_is_csrf_protected_and_the_exception_list_is_minimal(): void
    {
        $exceptions = (new \ReflectionClass(PreventRequestForgery::class))->getProperty('neverVerify')->getValue();
        $this->assertSame(['csp-report'], array_values($exceptions), 'only the browser-posted CSP report sink may skip CSRF');

        $checked = 0;

        /** @var RoutingRoute $route */
        foreach (Route::getRoutes() as $route) {
            $methods = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']);

            // webhooks/whatsapp: machine-to-machine, no cookie; protected by the HMAC signature (see WhatsAppWebhookTest), not CSRF
            if ($methods === [] || str_starts_with($route->uri(), 'api/') || in_array($route->uri(), ['up', 'webhooks/whatsapp'], true)) {
                continue;
            }

            $middleware = app('router')->gatherRouteMiddleware($route);
            $verified = collect($middleware)->contains(fn ($m) => is_string($m) && is_a($m, PreventRequestForgery::class, true));
            $this->assertTrue($verified, "{$route->uri()} [".implode('|', $methods).'] does not pass through CSRF verification');
            $this->assertNotContains($route->uri(), $exceptions === [] ? [] : array_diff($exceptions, ['csp-report']), "{$route->uri()} is CSRF-exempt");
            $checked++;
        }

        $this->assertGreaterThan(40, $checked);
    }

    public function test_every_api_route_requires_a_token_except_the_public_ones(): void
    {
        // analyzer/messages is HMAC-signed machine auth (VerifyAnalyzerSignature, owned by the lab agent), not a bearer-token route.
        $public = ['api/v1/ping', 'api/v1/auth/login', 'api/v1/analyzer/messages'];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') || in_array($route->uri(), $public, true)) {
                continue;
            }

            $middleware = app('router')->gatherRouteMiddleware($route);
            $this->assertContains('Illuminate\Auth\Middleware\Authenticate:sanctum', $middleware, "{$route->uri()} is reachable without a token");
            $this->assertContains('Illuminate\Routing\Middleware\ThrottleRequests:api', $middleware, "{$route->uri()} has no per-token rate limit");
        }
    }

    public function test_csrf_is_really_enforced_on_login_and_account_changes(): void
    {
        $user = User::factory()->create();
        $this->app['env'] = 'local';   // PreventRequestForgery is bypassed only while running as `testing`

        $this->post('/login', ['email' => 'a@b.test', 'password' => 'x'])->assertStatus(419);
        $this->actingAs($user)->put('/account/password', [])->assertStatus(419);
        $this->post('/logout')->assertStatus(419);
        $this->post('/csp-report', [])->assertNoContent();
    }
}
