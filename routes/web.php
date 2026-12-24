<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\BranchSwitchController;
use App\Http\Controllers\Platform\ActingCompanyController;
use App\Http\Controllers\Platform\PlatformController;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\PlatformAdminHome;
use Illuminate\Support\Facades\Route;

// Web installer: /install (404 once installed, see routes/install.php).
require __DIR__.'/install.php';

Route::redirect('/', '/dashboard')->middleware(PlatformAdminHome::class);

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login');

    // staff "forgot password": e-mailed one-time link; both steps use the password-reset limiter (per IP + per address)
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:password-reset')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'form'])->middleware('throttle:password-reset')->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'store'])->middleware('throttle:password-reset')->name('password.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::post('/branch/switch', BranchSwitchController::class)->name('branch.switch');

    // Platform admins only (checked in ActAsCompany): explicitly enter / leave one company, audited.
    Route::post('/platform/acting-company', [ActingCompanyController::class, 'store'])->name('platform.acting-company.store');
    Route::delete('/platform/acting-company', [ActingCompanyController::class, 'destroy'])->name('platform.acting-company.destroy');

    // Platform console: companies, plan caps, user counts, audited "enter company". Platform admins only (403 for company users).
    Route::middleware(EnsurePlatformAdmin::class)->prefix('platform')->name('platform.')->group(function () {
        Route::get('/', [PlatformController::class, 'console'])->name('console');
        Route::get('/companies', [PlatformController::class, 'companies'])->name('companies');
        // onboarding, suspension and usage (tools for the platform operator)
        Route::get('/companies/create', [PlatformController::class, 'create'])->name('companies.create');
        Route::post('/companies', [PlatformController::class, 'store'])->middleware('throttle:20,1')->name('companies.store');
        Route::post('/companies/{company}/suspend', [PlatformController::class, 'suspend'])->whereUuid('company')->name('companies.suspend');
        Route::post('/companies/{company}/reactivate', [PlatformController::class, 'reactivate'])->whereUuid('company')->name('companies.reactivate');
        Route::get('/usage', [PlatformController::class, 'usagePage'])->name('usage');
        Route::get('/usage/data', [PlatformController::class, 'usage'])->name('usage.data');
    });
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

// Money in / Money out: simple recording of expenses, income, supplier and client payments, drawer and bank transfers (see routes/finance.php).
require __DIR__.'/finance.php';

// Insurance & Claims (optional, off by default; per-company switch in Settings > Insurance): insurers, coverage, pre-auth, claims, remittances (see routes/insurance.php).
require __DIR__.'/insurance.php';

// Appointments and booking: calendar, bookings, route sheet, settings, signed public links (see routes/appointments.php).
require __DIR__.'/appointments.php';

// Integrations: WhatsApp Cloud API webhook + Settings > Integrations (see routes/integrations.php).
require __DIR__.'/integrations.php';

// Settings > Urdu font (Google Urdu fonts, company + personal choice; see routes/urdu_font.php).
require __DIR__.'/urdu_font.php';
// Settings > Features: owner switches for optional features (routes/features.php).
require __DIR__.'/features.php';
// Settings > General, Approval & signatures, Printing (routes/lab_settings.php).
require __DIR__.'/lab_settings.php';
// Settings > Backups and Settings > Import (data migration from an old system): routes/backups.php, routes/imports.php.
require __DIR__.'/backups.php';
require __DIR__.'/imports.php';
// Settings > Clinical sign-off: a pathologist signs off reference ranges and templates (routes/clinical_signoff.php).
require __DIR__.'/clinical_signoff.php';

// Platform tools: audit-log viewer (routes/audit.php), MIS reports library (routes/mis.php), SMS gateway settings (routes/sms.php).
require __DIR__.'/audit.php';
require __DIR__.'/mis.php';
require __DIR__.'/sms.php';

// Local-only UI kit + error-page previews (see routes/ui.php).
require __DIR__.'/ui.php';

// Referring-doctor portal and its staff-side management (see routes/doctor_portal.php).
require __DIR__.'/doctor_portal.php';

// Patient feedback and Settings > Report extras (see routes/feedback.php).
require __DIR__.'/feedback.php';

// Help dialog: topics, pictures, printable manual (see routes/help.php).
require __DIR__.'/help.php';
