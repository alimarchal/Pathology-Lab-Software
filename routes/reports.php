<?php

/*
| Reports: rendering, release, verification (public QR page), delivery, branding, signatures, other prints, patient-portal downloads.
| Included once from routes/web.php. Staff routes are permission-gated; ids are resolved through tenant + branch scoped queries, so a
| foreign id is a plain 404. Public verification routes are throttled and answer unknown / tampered / revoked links identically.
*/

use App\Http\Controllers\Reports\AutoFinalizeSettingsController;
use App\Http\Controllers\Reports\BrandingController;
use App\Http\Controllers\Reports\DeliveryController;
use App\Http\Controllers\Reports\DigitalSignatureController;
use App\Http\Controllers\Reports\PortalAccountController;
use App\Http\Controllers\Reports\PortalReportController;
use App\Http\Controllers\Reports\PrintController;
use App\Http\Controllers\Reports\ReportsController;
use App\Http\Controllers\Reports\ResultHistoryController;
use App\Http\Controllers\Reports\SplitSettingsController;
use App\Http\Controllers\Reports\VerificationController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

// ---- public: the QR / secure link (no login) ---------------------------------------------------------------------------------
// The QR prints the short form /v/{key} (shorter text = fewer QR modules = bigger, safer-to-scan modules); /verify/{key} stays valid too.
foreach (['verify' => 'reports.verify.', 'v' => 'reports.v.'] as $prefix => $name) {
    Route::prefix($prefix)->name($name)->middleware('throttle:'.config('reports.verify.per_minute', 20).',1,verify')->group(function () {
        Route::get('/{key}', [VerificationController::class, 'show'])->name('show');
        Route::post('/{key}', [VerificationController::class, 'unlock'])->middleware('throttle:10,1,verify-unlock')->name('unlock');
        Route::get('/{key}/pdf', [VerificationController::class, 'pdf'])->name('pdf');
        Route::get('/{key}/pdf/{sibling}', [VerificationController::class, 'pdf'])->whereUuid('sibling')->name('pdf.sibling');
    });
}

Route::middleware('auth')->group(function () {
    // ---- patient portal downloads (patient logins only) ----------------------------------------------------------------------
    Route::middleware('portal.account')->prefix('portal/reports')->name('portal.reports.')->group(function () {
        Route::get('/', [PortalReportController::class, 'index'])->middleware('permission:portal.view_own')->name('index');
        Route::get('/{labReport}', [PortalReportController::class, 'show'])->whereUuid('labReport')->middleware('permission:portal.view_own')->name('show');
        Route::get('/{labReport}/pdf', [PortalReportController::class, 'pdf'])->whereUuid('labReport')->middleware(['permission:portal.view_own', 'throttle:30,1'])->name('pdf');
    });
    Route::middleware('portal.account')->prefix('portal/trends')->name('portal.trends.')->group(function () {
        Route::get('/', [PortalReportController::class, 'trends'])->middleware('permission:portal.view_own')->name('index');
        Route::get('/{parameter}', [PortalReportController::class, 'trend'])->whereUuid('parameter')->middleware(['permission:portal.view_own', 'throttle:60,1'])->name('show');
    });

    // staff-only from here on: a patient login must never reach these even if it somehow held a permission
    Route::middleware(StaffOnly::class)->group(function () {
        Route::prefix('reports')->name('reports.')->group(function () {
            Route::get('/list', [ReportsController::class, 'index'])->middleware('permission:reports.view')->name('index');
            Route::get('/{labReport}', [ReportsController::class, 'show'])->whereUuid('labReport')->middleware('permission:reports.view')->name('show');
            Route::get('/{labReport}/pdf', [ReportsController::class, 'pdf'])->whereUuid('labReport')->middleware('permission:reports.print')->name('pdf');
            Route::get('/{labReport}/download', [ReportsController::class, 'download'])->whereUuid('labReport')->middleware('permission:reports.print')->name('download');
            Route::post('/{labReport}/regenerate', [ReportsController::class, 'regenerate'])->whereUuid('labReport')->middleware('permission:reports.sign')->name('regenerate');
            Route::post('/{labReport}/release', [ReportsController::class, 'release'])->whereUuid('labReport')->middleware('permission:reports.deliver')->name('release');
            Route::post('/{labReport}/verification-link', [ReportsController::class, 'reissueLink'])->whereUuid('labReport')->middleware('permission:reports.sign')->name('verification-link');
            Route::get('/{labReport}/deliveries', [DeliveryController::class, 'index'])->whereUuid('labReport')->middleware('permission:reports.view')->name('deliveries.index');
            Route::post('/{labReport}/deliveries', [DeliveryController::class, 'store'])->whereUuid('labReport')->middleware(['permission:reports.deliver', 'throttle:30,1,reports.deliveries.store'])->name('deliveries.store');
        });

        Route::post('/report-deliveries/{reportDelivery}/retry', [DeliveryController::class, 'retry'])->whereUuid('reportDelivery')->middleware('permission:reports.deliver')->name('reports.deliveries.retry');
        Route::delete('/report-tokens/{reportToken}', [DeliveryController::class, 'revoke'])->whereUuid('reportToken')->middleware('permission:reports.deliver')->name('reports.tokens.revoke');

        // ---- split of one visit into several printed reports (addendum 21.2) ---------------------------------------------------------
        Route::get('/orders/{order}/report-groups', [ReportsController::class, 'groups'])->whereUuid('order')->middleware('permission:reports.view')->name('reports.groups');
        Route::get('/reports-split', [SplitSettingsController::class, 'show'])->middleware('permission:branding.view')->name('reports.split.show');
        Route::put('/reports-split', [SplitSettingsController::class, 'update'])->middleware('permission:branding.manage')->name('reports.split.update');
        Route::get('/reports-auto-finalize', [AutoFinalizeSettingsController::class, 'show'])->middleware('permission:branding.view')->name('reports.auto-finalize.show');
        Route::put('/reports-auto-finalize', [AutoFinalizeSettingsController::class, 'update'])->middleware('permission:branding.manage')->name('reports.auto-finalize.update');

        // ---- result history (patient page drawer) ------------------------------------------------------------------------------------
        Route::get('/patients/{patient}/result-history', [ResultHistoryController::class, 'parameters'])->whereUuid('patient')->middleware('permission:results.view')->name('results.history.index');
        Route::get('/patients/{patient}/result-history/{parameter}', [ResultHistoryController::class, 'show'])->whereUuid(['patient', 'parameter'])->middleware('permission:results.view')->name('results.history.show');

        Route::get('/orders/{order}/report-preview', [ReportsController::class, 'preview'])->whereUuid('order')->middleware('permission:reports.print')->name('reports.preview');
        Route::post('/orders/{order}/reports', [ReportsController::class, 'generate'])->whereUuid('order')->middleware('permission:reports.sign')->name('reports.generate');

        // ---- letterhead & signatures ---------------------------------------------------------------------------------------------
        Route::prefix('branding')->name('branding.')->group(function () {
            Route::get('/profiles', [BrandingController::class, 'index'])->middleware('permission:branding.view')->name('index');
            Route::post('/profiles', [BrandingController::class, 'store'])->middleware('permission:branding.manage')->name('store');
            Route::get('/profiles/{brandingProfile}', [BrandingController::class, 'show'])->whereUuid('brandingProfile')->middleware('permission:branding.view')->name('show');
            Route::patch('/profiles/{brandingProfile}', [BrandingController::class, 'update'])->whereUuid('brandingProfile')->middleware('permission:branding.manage')->name('update');
            Route::delete('/profiles/{brandingProfile}', [BrandingController::class, 'destroy'])->whereUuid('brandingProfile')->middleware('permission:branding.manage')->name('destroy');
            Route::post('/profiles/{brandingProfile}/assets', [BrandingController::class, 'asset'])->whereUuid('brandingProfile')->middleware(['permission:branding.manage', 'throttle:upload'])->name('asset');
            Route::delete('/profiles/{brandingProfile}/assets/{kind}', [BrandingController::class, 'removeAsset'])->whereUuid('brandingProfile')->middleware('permission:branding.manage')->name('asset.remove');
            Route::get('/profiles/{brandingProfile}/preview', [BrandingController::class, 'preview'])->whereUuid('brandingProfile')->middleware('permission:branding.view')->name('preview');

            Route::get('/signatures', [BrandingController::class, 'signatures'])->middleware('permission:branding.view|signatures.manage|reports.sign')->name('signatures.index');
            Route::post('/signatures', [BrandingController::class, 'storeSignature'])->middleware('permission:signatures.manage')->name('signatures.store');
            Route::patch('/signatures/{userSignature}', [BrandingController::class, 'updateSignature'])->whereUuid('userSignature')->middleware('permission:signatures.manage')->name('signatures.update');
            // digital signature stamp: the signer himself (reports.sign) or a profile manager; ownership is re-checked in the controller
            Route::get('/signatures/settings', [DigitalSignatureController::class, 'settings'])->middleware('permission:branding.view|signatures.manage|reports.sign')->name('signatures.settings');
            Route::put('/signatures/settings', [DigitalSignatureController::class, 'updateSettings'])->middleware('permission:branding.manage')->name('signatures.settings.update');
            Route::put('/signatures/places', [DigitalSignatureController::class, 'updateSignatories'])->middleware('permission:branding.manage')->name('signatures.places.update');
            Route::get('/signatures/{userSignature}/image', [DigitalSignatureController::class, 'image'])->whereUuid('userSignature')->middleware('permission:signatures.manage|reports.sign')->name('signatures.image.show');
            Route::post('/signatures/{userSignature}/image', [DigitalSignatureController::class, 'storeImage'])->whereUuid('userSignature')->middleware(['permission:signatures.manage|reports.sign', 'throttle:upload'])->name('signatures.image');
            Route::delete('/signatures/{userSignature}/image', [DigitalSignatureController::class, 'destroyImage'])->whereUuid('userSignature')->middleware('permission:signatures.manage|reports.sign')->name('signatures.image.destroy');
            Route::patch('/signatures/{userSignature}/auto-sign', [DigitalSignatureController::class, 'autoSign'])->whereUuid('userSignature')->middleware('permission:signatures.manage|reports.sign')->name('signatures.auto');
            Route::delete('/signatures/{userSignature}', [BrandingController::class, 'destroySignature'])->whereUuid('userSignature')->middleware('permission:signatures.manage')->name('signatures.destroy');
        });

        // ---- other printable documents --------------------------------------------------------------------------------------------
        Route::prefix('print')->name('print.')->group(function () {
            Route::get('/invoices/{invoice}', [PrintController::class, 'invoice'])->whereUuid('invoice')->middleware('permission:invoices.print')->name('invoice');
            Route::get('/receipt', [PrintController::class, 'receipt'])->middleware('permission:invoices.print')->name('receipt');
            Route::get('/options', [PrintController::class, 'choices'])->middleware('permission:invoices.print')->name('options');
            Route::put('/default-format', [PrintController::class, 'setDefaultFormat'])->middleware(['permission:settings.update', 'throttle:30,1,reports.default-format'])->name('default-format');
            Route::get('/labels', [PrintController::class, 'labels'])->middleware('permission:samples.print_label')->name('labels');
            Route::post('/table', [PrintController::class, 'table'])->middleware(['permission:reports.print', 'throttle:20,1,reports.table'])->name('table');
        });

        // ---- patient portal logins (staff side) -------------------------------------------------------------------------------------
        Route::prefix('patients/{patient}/portal')->whereUuid('patient')->name('portal.account.')->group(function () {
            Route::get('/', [PortalAccountController::class, 'show'])->middleware('permission:portal.manage_accounts')->name('show');
            Route::post('/', [PortalAccountController::class, 'issue'])->middleware(['permission:portal.manage_accounts', 'throttle:10,1'])->name('issue');
            Route::post('/reset', [PortalAccountController::class, 'reset'])->middleware(['permission:portal.manage_accounts', 'throttle:10,1'])->name('reset');
            Route::patch('/', [PortalAccountController::class, 'toggle'])->middleware('permission:portal.manage_accounts')->name('toggle');
            Route::post('/release-session', [PortalAccountController::class, 'releaseSession'])->middleware(['permission:portal.manage_accounts', 'throttle:10,1'])->name('release-session');
            Route::post('/unlock', [PortalAccountController::class, 'unlock'])->middleware(['permission:portal.manage_accounts', 'throttle:10,1'])->name('unlock');
        });
    });
});
