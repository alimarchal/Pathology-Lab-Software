<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\BranchSwitchController;
use App\Http\Controllers\Platform\ActingCompanyController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::post('/branch/switch', BranchSwitchController::class)->name('branch.switch');

    // Platform admins only (checked in ActAsCompany): explicitly enter / leave one company, audited.
    Route::post('/platform/acting-company', [ActingCompanyController::class, 'store'])->name('platform.acting-company.store');
    Route::delete('/platform/acting-company', [ActingCompanyController::class, 'destroy'])->name('platform.acting-company.destroy');

});

// Users & Access, files, account security, patient portal session (see routes/access.php).
require __DIR__.'/access.php';

// Reports: QR verification, delivery, branding, prints, portal downloads (see routes/reports.php).
require __DIR__.'/reports.php';

// Lab operations: patients, orders, billing, samples, results, analyzer, notifications (see routes/lab.php).
require __DIR__.'/lab.php';

// Lab bench screens: samples, worklists, result sheet, approval queue, reports desk (see routes/ui_lab.php).
require __DIR__.'/ui_lab.php';

// Counter UI pages: patients, New order, orders, billing / cashier (see routes/ui_counter.php).
require __DIR__.'/ui_counter.php';

// AI-assisted analysis of results, decision support only (see routes/ai.php).
require __DIR__.'/ai.php';

// Back-office: dashboard, settings, catalog, masters, instruments, inventory, QC, branding (routes/admin.php API + routes/ui_admin.php pages).
require __DIR__.'/admin.php';
require __DIR__.'/ui_admin.php';

// Double-entry accounting: chart of accounts, journal, periods, party payments, banks, reports (see routes/accounting.php).
require __DIR__.'/accounting.php';
// Accounting screens (Inertia) under /books (see routes/ui_books.php).
require __DIR__.'/ui_books.php';

// Appointments and booking: calendar, bookings, route sheet, settings, signed public links (see routes/appointments.php).
require __DIR__.'/appointments.php';

// Integrations: WhatsApp Cloud API webhook + Settings > Integrations (see routes/integrations.php).
require __DIR__.'/integrations.php';

// Local-only UI kit + error-page previews (see routes/ui.php).
require __DIR__.'/ui.php';
