<?php

/*
| Patient feedback (public token link + staff dashboard) and Settings > Report extras. Included from routes/web.php.
*/

use App\Http\Controllers\Feedback\FeedbackController;
use App\Http\Controllers\Feedback\PublicFeedbackController;
use App\Http\Controllers\Lab\PatientVitalsController;
use App\Http\Controllers\Settings\ReportExtrasController;
use Illuminate\Support\Facades\Route;

// public: the link is the credential; strict throttles, answers are write-once
Route::get('/feedback/{token}', [PublicFeedbackController::class, 'show'])->where('token', '[0-9a-f.\-]{70,90}')->middleware('throttle:60,1')->name('feedback.public');
Route::post('/feedback/{token}', [PublicFeedbackController::class, 'store'])->where('token', '[0-9a-f.\-]{70,90}')->middleware('throttle:10,1')->name('feedback.public.store');

Route::middleware('auth')->group(function () {
    Route::get('/feedback', [FeedbackController::class, 'index'])->middleware('permission:feedback.view')->name('feedback.index');
    Route::post('/orders/{order}/feedback-link', [FeedbackController::class, 'link'])->whereUuid('order')->middleware(['permission:feedback.manage', 'throttle:30,1,feedback.feedback.link'])->name('feedback.link');
    Route::get('/settings/report-extras', [ReportExtrasController::class, 'show'])->middleware('permission:settings.update')->name('settings.report-extras.show');
    Route::put('/settings/print-colour-mode', [ReportExtrasController::class, 'printMode'])->middleware(['permission:settings.update', 'throttle:30,1,feedback.settings.print-colour-mode.update'])->name('settings.print-colour-mode.update');
    Route::put('/settings/print-sample-ids', [ReportExtrasController::class, 'printSampleIds'])->middleware(['permission:settings.update', 'throttle:30,1,feedback.settings.print-sample-ids.update'])->name('settings.print-sample-ids.update');
    Route::put('/settings/report-extras', [ReportExtrasController::class, 'update'])->middleware(['permission:settings.update', 'throttle:30,1,feedback.settings.report-extras.update'])->name('settings.report-extras.update');

    Route::get('/patients/{patient}/vitals', [PatientVitalsController::class, 'index'])->whereUuid('patient')->middleware('permission:patients.view')->name('patients.vitals.index');
    Route::post('/patients/{patient}/vitals', [PatientVitalsController::class, 'store'])->whereUuid('patient')->middleware(['permission:patients.update', 'throttle:60,1,feedback.patients.vitals.store'])->name('patients.vitals.store');
});
