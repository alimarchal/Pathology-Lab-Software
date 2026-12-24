<?php

/*
| Users & Access, branches, files, account security, patient portal session. Included from routes/web.php (so the `web` group applies:
| sessions, CSRF, tenant resolution, security headers). Every mutating route here is CSRF-protected; the one exception, the CSP
| violation sink, is listed in bootstrap/app.php and asserted by tests/Feature/Security/CsrfCoverageTest.
*/

use App\Http\Controllers\Access\BranchController;
use App\Http\Controllers\Access\PlanController;
use App\Http\Controllers\Access\RoleController;
use App\Http\Controllers\Access\UserController;
use App\Http\Controllers\Account\AccountSettingsController;
use App\Http\Controllers\Account\PasswordController;
use App\Http\Controllers\Account\TwoFactorController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\Portal\PortalSessionController;
use Illuminate\Support\Facades\Route;

// ---- public / guest ---------------------------------------------------------------------------------------------------------
Route::post('/csp-report', CspReportController::class)->middleware('throttle:csp-report')->name('csp.report');

// Signed, short-lived file link; checks tenant + branch + permission of the user named in the link again.
Route::get('/files/{attachment}', [AttachmentController::class, 'download'])->whereUuid('attachment')->middleware(['signed', 'throttle:download'])->name('attachments.download');

Route::middleware('guest')->group(function () {
    Route::get('/two-factor-challenge', [TwoFactorChallengeController::class, 'create'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])->middleware('throttle:two-factor');

    Route::get('/portal/login', [PortalSessionController::class, 'create'])->name('portal.login');
    Route::post('/portal/login', [PortalSessionController::class, 'store'])->middleware('throttle:portal-login')->name('portal.login.store');
});

// ---- any signed-in account --------------------------------------------------------------------------------------------------
Route::middleware('auth')->group(function () {
    // My settings: personal, separate from the company Settings hub
    Route::get('/account/settings', [AccountSettingsController::class, 'show'])->name('account.settings');
    Route::get('/account/preferences', [AccountSettingsController::class, 'preferences'])->middleware('throttle:60,1,access.account.preferences.show')->name('account.preferences.show');
    Route::put('/account/preferences', [AccountSettingsController::class, 'update'])->middleware('throttle:60,1,access.account.preferences')->name('account.preferences');
    Route::put('/account/default-branch', [AccountSettingsController::class, 'defaultBranch'])->middleware('throttle:30,1,access.account.default-branch')->name('account.default-branch');
    Route::post('/account/sessions/sign-out-others', [AccountSettingsController::class, 'signOutOthers'])->middleware('throttle:password-change')->name('account.sessions.sign-out-others');

    Route::get('/account/password', [PasswordController::class, 'edit'])->name('password.change');
    Route::put('/account/password', [PasswordController::class, 'update'])->middleware('throttle:password-change')->name('password.update');

    Route::get('/account/two-factor', [TwoFactorController::class, 'show'])->name('account.two-factor');
    Route::post('/account/two-factor', [TwoFactorController::class, 'begin'])->middleware('throttle:password-change')->name('account.two-factor.begin');
    Route::post('/account/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:password-change')->name('account.two-factor.confirm');
    Route::delete('/account/two-factor', [TwoFactorController::class, 'disable'])->middleware('throttle:password-change')->name('account.two-factor.disable');

    // ---- patient portal (patient logins only) ------------------------------------------------------------------------------
    Route::middleware('portal.account')->prefix('portal')->group(function () {
        Route::get('/', [PortalSessionController::class, 'home'])->middleware('permission:portal.view_own')->name('portal.home');
        Route::post('/logout', [PortalSessionController::class, 'destroy'])->name('portal.logout');
        Route::get('/password', [PasswordController::class, 'edit'])->name('portal.password');
        Route::put('/password', [PasswordController::class, 'update'])->middleware('throttle:password-change')->name('portal.password.update');
    });

    // ---- files (JSON; the same controller serves /api/v1) --------------------------------------------------------------------
    Route::prefix('attachments')->name('attachments.')->middleware('throttle:upload')->group(function () {
        Route::get('/', [AttachmentController::class, 'index'])->name('index');
        Route::post('/', [AttachmentController::class, 'store'])->name('store');
        Route::post('/uploads', [AttachmentController::class, 'initUpload'])->name('uploads.init');
        Route::post('/uploads/{attachment}/complete', [AttachmentController::class, 'completeUpload'])->whereUuid('attachment')->name('uploads.complete');
        Route::post('/{attachment}/link', [AttachmentController::class, 'link'])->whereUuid('attachment')->name('link');
        Route::delete('/{attachment}', [AttachmentController::class, 'destroy'])->whereUuid('attachment')->name('destroy');
    });

    // ---- Users & Access (company admin) ---------------------------------------------------------------------------------------
    Route::prefix('access')->name('access.')->group(function () {
        Route::get('/permissions', [RoleController::class, 'catalogueJson'])->middleware('permission:roles.view')->name('permissions');
        Route::get('/plan', [PlanController::class, 'show'])->middleware('permission:users.view')->name('plan');

        Route::prefix('users')->name('users.')->group(function () {
            Route::get('/', [UserController::class, 'index'])->middleware('permission:users.view')->name('index');
            Route::post('/', [UserController::class, 'store'])->middleware('permission:users.create')->name('store');
            Route::get('/{user}', [UserController::class, 'show'])->whereUuid('user')->middleware('permission:users.view')->name('show');
            Route::patch('/{user}', [UserController::class, 'update'])->whereUuid('user')->middleware('permission:users.update')->name('update');
            Route::post('/{user}/deactivate', [UserController::class, 'deactivate'])->whereUuid('user')->middleware('permission:users.delete')->name('deactivate');
            Route::post('/{user}/activate', [UserController::class, 'activate'])->whereUuid('user')->middleware('permission:users.delete')->name('activate');
            Route::post('/{user}/reset-password', [UserController::class, 'resetPassword'])->whereUuid('user')->middleware('permission:users.update')->name('reset-password');
            Route::put('/{user}/roles', [UserController::class, 'syncRoles'])->whereUuid('user')->middleware('permission:users.assign_roles')->name('roles');
            Route::put('/{user}/branches', [UserController::class, 'syncBranches'])->whereUuid('user')->middleware('permission:users.assign_roles')->name('branches');
            Route::put('/{user}/overrides', [UserController::class, 'setOverrides'])->whereUuid('user')->middleware('permission:users.assign_roles')->name('overrides');
            Route::get('/{user}/effective', [UserController::class, 'effective'])->whereUuid('user')->middleware('permission:users.view')->name('effective');
            Route::get('/{user}/effective/{permission}', [UserController::class, 'why'])->whereUuid('user')->middleware('permission:users.view')->name('why');
        });

        Route::prefix('roles')->name('roles.')->group(function () {
            Route::get('/', [RoleController::class, 'index'])->middleware('permission:roles.view')->name('index');
            Route::post('/', [RoleController::class, 'store'])->middleware('permission:roles.manage')->name('store');
            Route::get('/{role}', [RoleController::class, 'show'])->whereUuid('role')->middleware('permission:roles.view')->name('show');
            Route::patch('/{role}', [RoleController::class, 'update'])->whereUuid('role')->middleware('permission:roles.manage')->name('update');
            Route::delete('/{role}', [RoleController::class, 'destroy'])->whereUuid('role')->middleware('permission:roles.manage')->name('destroy');
        });

        Route::prefix('branches')->name('branches.')->group(function () {
            Route::get('/', [BranchController::class, 'index'])->middleware('permission:branches.view')->name('index');
            Route::post('/', [BranchController::class, 'store'])->middleware('permission:branches.manage')->name('store');
            Route::get('/{branch}', [BranchController::class, 'show'])->whereUuid('branch')->middleware('permission:branches.view')->name('show');
            Route::patch('/{branch}', [BranchController::class, 'update'])->whereUuid('branch')->middleware('permission:branches.manage')->name('update');
            Route::post('/{branch}/close', [BranchController::class, 'close'])->whereUuid('branch')->middleware('permission:branches.manage')->name('close');
            Route::post('/{branch}/reopen', [BranchController::class, 'reopen'])->whereUuid('branch')->middleware('permission:branches.manage')->name('reopen');
            Route::put('/{branch}/staff', [BranchController::class, 'syncStaff'])->whereUuid('branch')->middleware('permission:branches.manage')->name('staff');
            Route::post('/{branch}/branding', [BranchController::class, 'createBranding'])->whereUuid('branch')->middleware('permission:branches.manage')->name('branding');
        });
    });

    // Platform admins only (checked in the controller): sell / change a company plan.
    Route::put('/platform/companies/{company}/plan', [PlanController::class, 'update'])->whereUuid('company')->name('platform.companies.plan');
});
