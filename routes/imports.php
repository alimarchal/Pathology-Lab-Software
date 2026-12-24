<?php

/*
| Settings > Import: the wizard for data from an old system (upload, map columns, preview, confirm). One route set for all four kinds;
| each kind has its own permission (patients.import, referrers.import, accounting.opening_balances), checked in the controller. Included once from routes/web.php.
*/

use App\Http\Controllers\Settings\ImportController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->prefix('settings/import')->name('settings.import.')->group(function () {
    Route::get('/', [ImportController::class, 'show'])->name('show');
    Route::get('/templates/{kind}', [ImportController::class, 'template'])->name('template');
    Route::post('/{kind}/upload', [ImportController::class, 'upload'])->middleware('throttle:20,1,imports.upload')->name('upload');
    Route::post('/{kind}/preview', [ImportController::class, 'preview'])->middleware('throttle:60,1,imports.preview')->name('preview');
    Route::post('/{kind}/commit', [ImportController::class, 'commit'])->middleware('throttle:10,1,imports.commit')->name('commit');
});

// Legacy reports of one patient (read-only documents; the file itself opens through the normal signed attachment link).
Route::middleware(['auth', StaffOnly::class, 'permission:patients.view'])->get('/patients/{patient}/legacy-reports', [ImportController::class, 'legacyReports'])->whereUuid('patient')->name('patients.legacy-reports');
