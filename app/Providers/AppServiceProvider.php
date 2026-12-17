<?php

namespace App\Providers;

use App\Listeners\AuditRbacChanges;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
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
        $this->app->scoped(CurrentTenant::class);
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

        $rbac = AuditRbacChanges::class;
        Event::listen(RoleAttachedEvent::class, [$rbac, 'roleAttached']);
        Event::listen(RoleDetachedEvent::class, [$rbac, 'roleDetached']);
        Event::listen(PermissionAttachedEvent::class, [$rbac, 'permissionAttached']);
        Event::listen(PermissionDetachedEvent::class, [$rbac, 'permissionDetached']);
    }
}
