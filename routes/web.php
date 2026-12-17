<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\BranchSwitchController;
use App\Http\Controllers\Platform\ActingCompanyController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::redirect('/', '/dashboard');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:30,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::post('/branch/switch', BranchSwitchController::class)->name('branch.switch');

    // Platform admins only (checked in ActAsCompany): explicitly enter / leave one company, audited.
    Route::post('/platform/acting-company', [ActingCompanyController::class, 'store'])->name('platform.acting-company.store');
    Route::delete('/platform/acting-company', [ActingCompanyController::class, 'destroy'])->name('platform.acting-company.destroy');

    Route::get('/dashboard', fn () => Inertia::render('Dashboard'))->name('dashboard')->middleware('permission:dashboard.view');

    // Placeholder module routes so sidebar links resolve; replaced as modules are built.
    $modules = [
        'patients' => 'patients.view', 'orders' => 'orders.view', 'samples' => 'samples.view',
        'results' => 'results.view', 'reports' => 'reports.view', 'billing' => 'invoices.view',
        'inventory' => 'items.view', 'catalog' => 'tests.view', 'settings' => 'settings.view',
    ];

    foreach ($modules as $module => $permission) {
        Route::get("/{$module}", fn () => Inertia::render('ComingSoon', ['module' => ucfirst($module)]))
            ->name($module)->middleware("permission:{$permission}");
    }
});
