<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::redirect('/', '/dashboard');

Route::get('/dashboard', fn () => Inertia::render('Dashboard'))->name('dashboard');

// Stub: UI only. Real authentication (Fortify/Sanctum + tenancy) arrives in phase 1.
Route::get('/login', fn () => Inertia::render('Auth/Login'))->name('login');

// Placeholder module routes so sidebar links resolve; replaced as modules are built.
foreach (['patients', 'orders', 'samples', 'results', 'reports', 'billing', 'inventory', 'catalog', 'settings'] as $module) {
    Route::get("/{$module}", fn () => Inertia::render('ComingSoon', ['module' => ucfirst($module)]))->name($module);
}
