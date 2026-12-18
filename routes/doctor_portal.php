<?php

/*
| Referring-doctor portal (the doctor's own login) and its staff-side management. Included from routes/web.php, so the `web` group applies: sessions,
| CSRF, tenant resolution, security headers, EnforceReferrerSession (a referrer account reaches `doctor.*` routes only). Every mutating route is CSRF-protected.
*/

use App\Http\Controllers\Admin\ReferrerPortalAccessController;
use App\Http\Controllers\Doctor\DoctorPasswordController;
use App\Http\Controllers\Doctor\DoctorPortalController;
use App\Http\Controllers\Doctor\DoctorSessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/doctor/login', [DoctorSessionController::class, 'create'])->name('doctor.login');
    Route::post('/doctor/login', [DoctorSessionController::class, 'store'])->middleware('throttle:portal-login')->name('doctor.login.store');
});

Route::middleware(['auth', 'referrer.account'])->prefix('doctor')->name('doctor.')->group(function () {
    Route::post('/logout', [DoctorSessionController::class, 'destroy'])->name('logout');
    Route::get('/password', [DoctorPasswordController::class, 'edit'])->name('password');
    Route::put('/password', [DoctorPasswordController::class, 'update'])->middleware('throttle:password-change')->name('password.update');

    Route::middleware('permission:referrer_portal.view')->group(function () {
        Route::get('/', [DoctorPortalController::class, 'home'])->name('home');
        Route::get('/orders', [DoctorPortalController::class, 'orders'])->name('orders');
        Route::get('/commissions', [DoctorPortalController::class, 'commissions'])->name('commissions');
        Route::get('/profile', [DoctorPortalController::class, 'profile'])->name('profile');
        Route::patch('/profile', [DoctorPortalController::class, 'updateProfile'])->name('profile.update');
        Route::get('/reports/{report}/pdf', [DoctorPortalController::class, 'pdf'])->whereUuid('report')->middleware('throttle:30,1')->name('reports.pdf');
        Route::post('/notifications/read', [DoctorPortalController::class, 'readAllNotifications'])->name('notifications.read-all');
        Route::post('/notifications/{notification}/read', [DoctorPortalController::class, 'readNotification'])->whereUuid('notification')->name('notifications.read');
    });
});

// ---- staff side: issue / reset / disable the doctor's login from the referrer screen -------------------------------------------------
Route::middleware('auth')->prefix('admin/api/referrers')->name('admin.referrers.portal.')->group(function () {
    Route::get('/portal-settings', [ReferrerPortalAccessController::class, 'settings'])->middleware('permission:referrers.portal_manage')->name('settings');
    Route::put('/portal-settings', [ReferrerPortalAccessController::class, 'updateSettings'])->middleware('permission:referrers.portal_manage')->name('settings.update');

    Route::prefix('{referrer}/portal')->whereUuid('referrer')->group(function () {
        Route::get('/', [ReferrerPortalAccessController::class, 'show'])->middleware('permission:referrers.portal_manage')->name('show');
        Route::post('/', [ReferrerPortalAccessController::class, 'issue'])->middleware(['permission:referrers.portal_manage', 'throttle:10,1'])->name('issue');
        Route::post('/reset', [ReferrerPortalAccessController::class, 'reset'])->middleware(['permission:referrers.portal_manage', 'throttle:10,1'])->name('reset');
        Route::patch('/', [ReferrerPortalAccessController::class, 'toggle'])->middleware('permission:referrers.portal_manage')->name('toggle');
        Route::post('/release-session', [ReferrerPortalAccessController::class, 'releaseSession'])->middleware(['permission:referrers.portal_manage', 'throttle:10,1'])->name('release-session');
        Route::post('/unlock', [ReferrerPortalAccessController::class, 'unlock'])->middleware(['permission:referrers.portal_manage', 'throttle:10,1'])->name('unlock');
    });
});
