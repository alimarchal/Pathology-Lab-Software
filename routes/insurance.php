<?php

/*
| Insurance & Claims (optional module, switched on per company in Settings > Insurance). Included once from routes/web.php.
| Every route except the settings page sits behind EnsureInsuranceEnabled (404 while the lab has the module off or its plan excludes it)
| and a `permission:` check (the permissions only exist while the module is on). Pages answer Inertia for browsers and JSON for `Accept: application/json`.
*/

use App\Http\Controllers\Insurance\ClaimController;
use App\Http\Controllers\Insurance\CoverageController;
use App\Http\Controllers\Insurance\InsuranceDashboardController;
use App\Http\Controllers\Insurance\InsuranceReportController;
use App\Http\Controllers\Insurance\InsuranceSettingsController;
use App\Http\Controllers\Insurance\InsurerController;
use App\Http\Controllers\Insurance\PreauthController;
use App\Http\Controllers\Insurance\RemittanceController;
use App\Http\Controllers\Insurance\SubmissionController;
use App\Http\Middleware\Insurance\EnsureInsuranceEnabled;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->group(function () {
    // the owner's switch: reachable while the module is off (that is where it is turned on)
    Route::get('/settings/insurance', [InsuranceSettingsController::class, 'show'])->middleware('permission:settings.update')->name('insurance.settings');
    Route::put('/settings/insurance', [InsuranceSettingsController::class, 'update'])->middleware('permission:settings.update')->name('insurance.settings.update');

    Route::middleware(EnsureInsuranceEnabled::class)->prefix('insurance')->name('insurance.')->group(function () {
        $finance = 'permission:claims.create|claims.submit|claims.post_remittance|insurance.reports';

        Route::get('/', [InsuranceDashboardController::class, 'index'])->middleware($finance)->name('dashboard');

        // ---- insurers, panels, plans, rules, denial reasons
        Route::get('/insurers', [InsurerController::class, 'index'])->middleware('permission:insurance.view')->name('insurers');
        Route::get('/insurers/{insurer}', [InsurerController::class, 'show'])->whereUuid('insurer')->middleware('permission:insurance.view')->name('insurers.show');
        Route::post('/insurers', [InsurerController::class, 'store'])->middleware('permission:insurance.manage')->name('insurers.store');
        Route::put('/insurers/{insurer}', [InsurerController::class, 'update'])->whereUuid('insurer')->middleware('permission:insurance.manage')->name('insurers.update');
        Route::post('/insurers/{insurer}/panels', [InsurerController::class, 'storePanel'])->whereUuid('insurer')->middleware('permission:insurance.manage')->name('panels.store');
        Route::put('/panels/{panel}', [InsurerController::class, 'updatePanel'])->whereUuid('panel')->middleware('permission:insurance.manage')->name('panels.update');
        Route::put('/panels/{panel}/rules', [InsurerController::class, 'syncRules'])->whereUuid('panel')->middleware('permission:insurance.manage')->name('panels.rules');
        Route::post('/panels/{panel}/plans', [InsurerController::class, 'storePlan'])->whereUuid('panel')->middleware('permission:insurance.manage')->name('plans.store');
        Route::put('/plans/{plan}', [InsurerController::class, 'updatePlan'])->whereUuid('plan')->middleware('permission:insurance.manage')->name('plans.update');
        Route::get('/denial-reasons', [InsurerController::class, 'reasonsIndex'])->middleware('permission:insurance.view')->name('reasons');
        Route::post('/denial-reasons', [InsurerController::class, 'storeReason'])->middleware('permission:insurance.manage')->name('reasons.store');
        Route::put('/denial-reasons/{reason}', [InsurerController::class, 'updateReason'])->whereUuid('reason')->middleware('permission:insurance.manage')->name('reasons.update');

        // ---- patient coverage + eligibility
        Route::get('/patients/{patient}/coverages', [CoverageController::class, 'forPatient'])->whereUuid('patient')->middleware('permission:insurance.view')->name('patient.coverages');
        Route::post('/patients/{patient}/coverages', [CoverageController::class, 'store'])->whereUuid('patient')->middleware('permission:insurance.verify|insurance.manage')->name('coverages.store');
        Route::put('/coverages/{coverage}', [CoverageController::class, 'update'])->whereUuid('coverage')->middleware('permission:insurance.verify|insurance.manage')->name('coverages.update');
        Route::post('/coverages/{coverage}/verify', [CoverageController::class, 'verify'])->whereUuid('coverage')->middleware('permission:insurance.verify')->name('coverages.verify');
        Route::post('/coverages/{coverage}/check-online', [CoverageController::class, 'checkOnline'])->whereUuid('coverage')->middleware('permission:insurance.verify')->name('coverages.check-online');

        // ---- pre-authorisations
        Route::get('/preauths', [PreauthController::class, 'index'])->middleware('permission:insurance.preauth|insurance.view')->name('preauths');
        Route::get('/preauths/{preauth}', [PreauthController::class, 'show'])->whereUuid('preauth')->middleware('permission:insurance.preauth|insurance.view')->name('preauths.show');
        Route::post('/preauths', [PreauthController::class, 'store'])->middleware('permission:insurance.preauth')->name('preauths.store');
        Route::post('/preauths/{preauth}/decide', [PreauthController::class, 'decide'])->whereUuid('preauth')->middleware('permission:insurance.preauth')->name('preauths.decide');
        Route::post('/preauths/{preauth}/cancel', [PreauthController::class, 'cancel'])->whereUuid('preauth')->middleware('permission:insurance.preauth')->name('preauths.cancel');

        // ---- claims
        Route::get('/claims', [ClaimController::class, 'index'])->middleware($finance)->name('claims');
        Route::get('/claims/{claim}', [ClaimController::class, 'show'])->whereUuid('claim')->middleware($finance)->name('claims.show');
        Route::post('/claims/{claim}/ready', [ClaimController::class, 'ready'])->whereUuid('claim')->middleware('permission:claims.create')->name('claims.ready');
        Route::post('/claims/{claim}/unready', [ClaimController::class, 'unready'])->whereUuid('claim')->middleware('permission:claims.create')->name('claims.unready');
        Route::post('/claims/{claim}/cancel', [ClaimController::class, 'cancel'])->whereUuid('claim')->middleware('permission:claims.create')->name('claims.cancel');
        Route::post('/claims/{claim}/close', [ClaimController::class, 'close'])->whereUuid('claim')->middleware('permission:claims.create')->name('claims.close');
        Route::post('/claims/{claim}/acknowledge', [ClaimController::class, 'acknowledge'])->whereUuid('claim')->middleware('permission:claims.submit')->name('claims.acknowledge');
        Route::post('/claims/{claim}/review', [ClaimController::class, 'review'])->whereUuid('claim')->middleware('permission:claims.submit')->name('claims.review');
        Route::post('/claims/{claim}/decide', [ClaimController::class, 'decide'])->whereUuid('claim')->middleware('permission:claims.submit')->name('claims.decide');
        Route::post('/claims/{claim}/appeal', [ClaimController::class, 'appeal'])->whereUuid('claim')->middleware('permission:claims.submit')->name('claims.appeal');
        Route::post('/claims/{claim}/resubmit', [ClaimController::class, 'resubmit'])->whereUuid('claim')->middleware('permission:claims.submit')->name('claims.resubmit');
        Route::post('/claims/{claim}/write-off', [ClaimController::class, 'writeOff'])->whereUuid('claim')->middleware('permission:claims.write_off')->name('claims.write-off');

        // ---- submissions (batches to an insurer)
        Route::get('/submissions', [SubmissionController::class, 'index'])->middleware($finance)->name('submissions');
        Route::get('/submissions/{submission}', [SubmissionController::class, 'show'])->whereUuid('submission')->middleware($finance)->name('submissions.show');
        Route::get('/submissions/{submission}/pdf', [SubmissionController::class, 'pdf'])->whereUuid('submission')->middleware($finance)->name('submissions.pdf');
        Route::get('/submissions/{submission}/csv', [SubmissionController::class, 'csv'])->whereUuid('submission')->middleware($finance)->name('submissions.csv');
        Route::post('/submissions', [SubmissionController::class, 'store'])->middleware('permission:claims.submit')->name('submissions.store');
        Route::post('/submissions/{submission}/send', [SubmissionController::class, 'send'])->whereUuid('submission')->middleware('permission:claims.submit')->name('submissions.send');
        Route::post('/submissions/{submission}/cancel', [SubmissionController::class, 'cancel'])->whereUuid('submission')->middleware('permission:claims.submit')->name('submissions.cancel');

        // ---- remittances (money from insurers)
        Route::get('/remittances', [RemittanceController::class, 'index'])->middleware($finance)->name('remittances');
        Route::get('/remittances/{remittance}', [RemittanceController::class, 'show'])->whereUuid('remittance')->middleware($finance)->name('remittances.show');
        Route::get('/insurers/{insurer}/open-claims', [RemittanceController::class, 'openClaims'])->whereUuid('insurer')->middleware('permission:claims.post_remittance')->name('insurers.open-claims');
        Route::post('/remittances', [RemittanceController::class, 'store'])->middleware('permission:claims.post_remittance')->name('remittances.store');
        Route::post('/remittances/{remittance}/apply', [RemittanceController::class, 'apply'])->whereUuid('remittance')->middleware('permission:claims.post_remittance')->name('remittances.apply');
        Route::post('/remittances/{remittance}/void', [RemittanceController::class, 'void'])->whereUuid('remittance')->middleware('permission:claims.write_off')->name('remittances.void');

        // ---- reports
        Route::get('/reports', [InsuranceReportController::class, 'index'])->middleware('permission:insurance.reports')->name('reports');
        Route::get('/reports/{report}/csv', [InsuranceReportController::class, 'csv'])->middleware('permission:insurance.reports')->name('reports.csv');
    });
});
