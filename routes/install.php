<?php

use App\Http\Controllers\Install\InstallController;
use App\Http\Middleware\AllowTransferredWork;
use App\Http\Middleware\EnforcePortalSession;
use App\Http\Middleware\EnsurePasswordIsCurrent;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web installer (/install). Gone (404) as soon as storage/app/installed.json exists: see App\Http\Middleware\EnsureInstalled.
|--------------------------------------------------------------------------
| The installer must work with no database and no tenant, so the tenant / Inertia middleware of the normal web group is removed here.
| CSRF, cookies and the (file) session stay on.
*/
Route::prefix('install')->name('install.')
    ->withoutMiddleware([ResolveTenant::class, AllowTransferredWork::class, EnsurePasswordIsCurrent::class, EnforcePortalSession::class, HandleInertiaRequests::class])
    ->middleware('throttle:installer')
    ->group(function () {
        Route::get('/', [InstallController::class, 'page'])->name('page');
        Route::get('/api/state', [InstallController::class, 'state'])->name('state');
        Route::post('/api/unlock', [InstallController::class, 'unlock'])->middleware('throttle:installer-key')->name('unlock');
        Route::post('/api/locale', [InstallController::class, 'locale'])->name('locale');
        Route::post('/api/welcome', [InstallController::class, 'welcome'])->name('welcome');
        Route::post('/api/back', [InstallController::class, 'back'])->name('back');
        Route::post('/api/terms', [InstallController::class, 'terms'])->name('terms');
        Route::post('/api/requirements', [InstallController::class, 'requirements'])->name('requirements');
        Route::post('/api/fix', [InstallController::class, 'fix'])->name('fix');
        Route::post('/api/database', [InstallController::class, 'database'])->middleware('throttle:installer-db')->name('database');
        Route::post('/api/options', [InstallController::class, 'options'])->name('options');
        Route::post('/api/tasks/{group}/run', [InstallController::class, 'run'])->where('group', 'infra|provision|finish')->name('run');
        Route::post('/api/tasks/{group}/retry', [InstallController::class, 'retry'])->where('group', 'infra|provision|finish')->name('retry');
        Route::post('/api/company', [InstallController::class, 'company'])->name('company');
        Route::post('/api/branding', [InstallController::class, 'branding'])->name('branding');
        Route::post('/api/integrations', [InstallController::class, 'integrations'])->name('integrations');
    });
