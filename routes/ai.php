<?php

/*
| AI-assisted analysis of results (addendum 17/17b). Decision support only. Included once from routes/web.php (web group: session, CSRF, tenant).
| Every route is permission-gated by AiAnalysisPolicy (ai.view / ai.request / ai.review / ai.configure). Contracts: docs/api/ai-contracts.md
*/

use App\Http\Controllers\Ai\AiAnalysisController;
use App\Http\Controllers\Ai\AiSettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('lab/ai')->name('ai.')->group(function () {
    Route::get('settings', [AiSettingsController::class, 'show'])->name('settings.show');
    Route::put('settings', [AiSettingsController::class, 'update'])->middleware('throttle:20,1,ai.settings.update')->name('settings.update');
    Route::post('settings/consent', [AiSettingsController::class, 'consent'])->middleware('throttle:20,1,ai.settings.consent')->name('settings.consent');
    Route::get('usage', [AiSettingsController::class, 'usage'])->name('usage');

    Route::get('analyses', [AiAnalysisController::class, 'index'])->name('analyses.index');
    Route::get('orders/{order}/analyses', [AiAnalysisController::class, 'forOrder'])->whereUuid('order')->name('orders.analyses');
    Route::post('orders/{order}/analyses', [AiAnalysisController::class, 'store'])->whereUuid('order')->middleware('throttle:30,1,ai.orders.analyses.store')->name('orders.analyses.store');
    Route::get('analyses/{analysis}', [AiAnalysisController::class, 'show'])->whereUuid('analysis')->name('analyses.show');
    Route::post('analyses/{analysis}/review', [AiAnalysisController::class, 'review'])->whereUuid('analysis')->middleware('throttle:60,1,ai.analyses.review')->name('analyses.review');
    Route::post('analyses/{analysis}/print', [AiAnalysisController::class, 'printToggle'])->whereUuid('analysis')->middleware('throttle:60,1,ai.analyses.print')->name('analyses.print');
    Route::post('analyses/{analysis}/patient-summary', [AiAnalysisController::class, 'patientSummary'])->whereUuid('analysis')->middleware('throttle:20,1,ai.analyses.patient-summary')->name('analyses.patient-summary');
    Route::post('analyses/{analysis}/patient-summary/approve', [AiAnalysisController::class, 'approvePatientSummary'])->whereUuid('analysis')->middleware('throttle:60,1,ai.analyses.patient-summary.approve')->name('analyses.patient-summary.approve');
});
