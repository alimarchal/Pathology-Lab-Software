<?php

use App\Http\Middleware\AllowTransferredWork;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnforcePortalSession;
use App\Http\Middleware\EnforceReferrerSession;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsurePasswordIsCurrent;
use App\Http\Middleware\EnsurePortalAccount;
use App\Http\Middleware\EnsureReferrerAccount;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveApiTenant;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TokenPermission;
use App\Support\Api\ApiErrors;
use App\Support\Http\ErrorPage;
use App\Support\Install\EnvBootstrap;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Not installed yet: create .env from .env.example, generate APP_KEY and the runtime folders before the framework reads them (no-op once installed).
EnvBootstrap::run(dirname(__DIR__));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only proxies listed in TRUSTED_PROXIES (comma separated IPs/CIDRs, or "*" behind a trusted load balancer) may set
        // X-Forwarded-*; empty = trust nobody. Without this, clients could spoof their IP in rate limits and audit logs.
        $proxies = trim((string) env('TRUSTED_PROXIES', ''));
        $middleware->trustProxies(
            at: $proxies === '' ? [] : ($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies))),
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Until the installer has finished every request is sent to /install; afterwards /install* is a 404 (one static read per request).
        $middleware->prepend(EnsureInstalled::class);
        // a signed-out doctor goes to the doctor sign-in, everyone else to the staff sign-in (as before)
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('doctor', 'doctor/*') ? route('doctor.login') : route('login'));

        $middleware->prepend(AssignRequestId::class);
        $middleware->authenticateSessions();

        $middleware->web(append: [
            ResolveTenant::class,
            AllowTransferredWork::class,
            EnsurePasswordIsCurrent::class,
            EnforcePortalSession::class,
            EnforceReferrerSession::class,
            SecurityHeaders::class,
            HandleInertiaRequests::class,
        ]);
        $middleware->api(append: [SecurityHeaders::class]);

        // The CSP violation sink is posted by the browser itself, without a CSRF token. Nothing else may be listed here
        // (tests/Feature/Security/CsrfCoverageTest fails if it grows).
        $middleware->validateCsrfTokens(except: ['csp-report']);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'ability' => CheckForAnyAbility::class,
            'abilities' => CheckAbilities::class,
            'token.permission' => TokenPermission::class,
            'api.tenant' => ResolveApiTenant::class,
            'portal.account' => EnsurePortalAccount::class,
            'referrer.account' => EnsureReferrerAccount::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The public report page keeps a visitor's session for the CSRF token. If the page was open longer than the session lifetime the form
        // posts a stale token (419): send the patient back to a fresh form with a plain message instead of an error page.
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 419 && in_array($request->route()?->getName(), ['reports.v.unlock', 'reports.verify.unlock'], true)) {
                return redirect()->route(str_replace('unlock', 'show', (string) $request->route()->getName()), $request->route('key'))->with('verify_error', 'expired');
            }

            return null;
        });
        $exceptions->render(fn (Throwable $e, Request $request) => ApiErrors::render($e, $request));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // A page opened directly (typed address, old bookmark, no permission) gets the app's own error page instead of the framework's plain one.
        // Inertia visits keep the raw response: the client shows its overlay for those (components/shell/AppProviders.tsx).
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request) => ErrorPage::for($response, $request));
    })->create();
