<?php

namespace App\Providers;

use App\Listeners\AuditRbacChanges;
use App\Models\Platform\PersonalAccessToken;
use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Insurance\EligibilityGateway;
use App\Services\Insurance\NullEligibilityGateway;
use App\Support\Database\MariaDb\Connection as MariaDbConnection;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\RawQueryScope;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection as DatabaseConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        DatabaseConnection::resolverFor('mariadb', fn (...$arguments) => new MariaDbConnection(...$arguments));
        $this->app->scoped(CurrentTenant::class);
        $this->app->scoped(EffectivePermissions::class);
        $this->app->bind(EligibilityGateway::class, NullEligibilityGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // N+1 guard: any lazy-loaded relation throws in local/testing so it is fixed before production (where it is only a log line).
        Model::preventLazyLoading(! $this->app->isProduction());

        if ($this->app->isProduction()) {
            Model::handleLazyLoadingViolationUsing(fn ($model, $relation) => logger()->warning('Lazy loading', ['model' => $model::class, 'relation' => $relation]));
        }

        // A platform admin who explicitly entered a company (audited ActAsCompany) acts with full rights inside it;
        // without an acting company this returns null and normal permission checks apply (they hold no tenant roles).
        Gate::before(fn ($user) => $user instanceof User && $user->isPlatformAdmin() && app(CurrentTenant::class)->actingCompanyId() !== null ? true : null);

        // Per-user DENIES and plan-disabled modules win over everything granted (User::hasPermissionTo enforces the same rule for
        // Spatie's own gate callback, middleware and direct calls; this is the explicit, order-independent second line).
        Gate::before(fn ($user, $ability) => $user instanceof User && is_string($ability) && app(EffectivePermissions::class)->isBlocked($user, $ability) ? false : null);

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Password::defaults(function () {
            $rule = Password::min((int) config('access.password.min_length', 10))->mixedCase()->numbers();

            return $this->app->isProduction() || config('access.password.check_breached') ? $rule->uncompromised(3) : $rule;
        });

        // DB::table(...)->forCompany(): the company filter for raw queries that bypass the Eloquent scope
        RawQueryScope::register();

        $this->rateLimiters();

        $rbac = AuditRbacChanges::class;
        Event::listen(RoleAttachedEvent::class, [$rbac, 'roleAttached']);
        Event::listen(RoleDetachedEvent::class, [$rbac, 'roleDetached']);
        Event::listen(PermissionAttachedEvent::class, [$rbac, 'permissionAttached']);
        Event::listen(PermissionDetachedEvent::class, [$rbac, 'permissionDetached']);
    }

    /** Named limiters used by routes (`throttle:name`). Every sensitive endpoint has its own bucket. */
    private function rateLimiters(): void
    {
        $tooMany = fn (string $message = 'Too many attempts. Please wait and try again.') => fn (Request $request, array $headers) => $request->is('api/*')
            ? response()->json(['error' => ['code' => 'too_many_requests', 'message' => $message, 'status' => 429, 'request_id' => $request->attributes->get('request_id')]], 429, $headers)
            : response($message, 429, $headers);

        // installer: generous for the wizard's own polling, strict for the key and for database probes (no scanning through this form)
        RateLimiter::for('installer', fn (Request $r) => Limit::perMinute(240)->by('installer|'.$r->ip())->response($tooMany()));
        RateLimiter::for('installer-key', fn (Request $r) => Limit::perMinute(8)->by('installer-key|'.$r->ip())->response($tooMany('Too many attempts. Wait a minute and try again.')));
        RateLimiter::for('installer-db', fn (Request $r) => Limit::perMinute(20)->by('installer-db|'.$r->ip())->response($tooMany()));
        RateLimiter::for('login', fn (Request $r) => Limit::perMinute(30)->by('login|'.$r->ip())->response($tooMany()));
        RateLimiter::for('portal-login', fn (Request $r) => Limit::perMinute(20)->by('portal|'.$r->ip())->response($tooMany()));
        RateLimiter::for('two-factor', fn (Request $r) => Limit::perMinute(10)->by('2fa|'.$r->ip())->response($tooMany()));
        RateLimiter::for('password-reset', fn (Request $r) => [
            Limit::perMinute(5)->by('pwreset|'.$r->ip())->response($tooMany()),
            Limit::perHour(10)->by('pwreset-email|'.sha1(mb_strtolower((string) $r->input('email'))))->response($tooMany()),
        ]);
        RateLimiter::for('password-change', fn (Request $r) => Limit::perMinute(6)->by('pwchange|'.($r->user()?->getKey() ?? $r->ip()))->response($tooMany()));
        RateLimiter::for('upload', fn (Request $r) => Limit::perMinute(60)->by('upload|'.($r->user()?->getKey() ?? $r->ip()))->response($tooMany()));
        RateLimiter::for('download', fn (Request $r) => Limit::perMinute(120)->by('dl|'.($r->query('u') ?? $r->ip()))->response($tooMany()));
        // Public QR / verification pages: tight, keyed by IP and by the token path segment so one leaked link cannot be hammered.
        RateLimiter::for('report-verify', fn (Request $r) => [
            Limit::perMinute(30)->by('verify|'.$r->ip())->response($tooMany()),
            Limit::perMinute(10)->by('verify-token|'.sha1((string) $r->path()))->response($tooMany()),
        ]);
        RateLimiter::for('csp-report', fn (Request $r) => Limit::perMinute(30)->by('csp|'.$r->ip()));
        // Public appointment pages (signed links): per IP, and per link so one leaked URL cannot be hammered. Public booking: few new bookings per hour per IP.
        RateLimiter::for('public-appointments', fn (Request $r) => [
            Limit::perMinute((int) config('appointments.public.per_minute', 20))->by('apt-pub|'.$r->ip())->response($tooMany()),
            Limit::perMinute(30)->by('apt-pub-link|'.sha1((string) $r->path()))->response($tooMany()),
        ]);
        RateLimiter::for('public-booking', fn (Request $r) => Limit::perHour((int) config('appointments.public.bookings_per_hour', 6))->by('apt-book|'.$r->ip())->response($tooMany()));

        // API: anonymous traffic by IP; authenticated by token id with the per-token limit stored on the token.
        RateLimiter::for('api-ip', fn (Request $r) => Limit::perMinute(300)->by('apiip|'.$r->ip())->response($tooMany()));
        RateLimiter::for('api-login', fn (Request $r) => Limit::perMinute((int) config('access.api.login_rate_limit', 10))->by('apilogin|'.$r->ip().'|'.sha1(mb_strtolower((string) $r->input('login'))))->response($tooMany()));
        RateLimiter::for('api', function (Request $r) use ($tooMany) {
            $token = $r->user()?->currentAccessToken();

            return $token instanceof PersonalAccessToken
                ? Limit::perMinute($token->rate_limit_per_minute ?? (int) config('access.api.default_rate_limit', 120))->by('tok|'.$token->getKey())->response($tooMany('Rate limit exceeded for this token.'))
                : Limit::perMinute(30)->by('api-anon|'.$r->ip())->response($tooMany());
        });
    }
}
