<?php

/*
| Lab bench screens (Inertia pages) and the small JSON glue they need.
| Included once from routes/web.php. Data comes from the existing lab / reports endpoints (docs/api/*); the only new JSON endpoints are the
| home-visit list/outcomes. Page routes carry the same permission as the screen's main action; policies still guard every JSON call.
*/

use App\Http\Controllers\Lab\AnalyzerController;
use App\Http\Controllers\Lab\HomeVisitController;
use App\Http\Controllers\Lab\SampleController;
use App\Http\Controllers\Lab\SampleTransferController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    // ---- samples: receive / all tubes (Lab/Samples/Index), collection desk (scan, collect, reject, home visits)
    Route::get('/samples', [SampleController::class, 'index'])->middleware('permission:samples.view')->name('samples');
    Route::get('/samples/transfers', [SampleTransferController::class, 'index'])->middleware('permission:samples.transfer|samples.receive_transfer')->name('samples.transfers');
    Route::get('/samples/collect', fn () => Inertia::render('Lab/Samples/Collect'))->middleware('permission:samples.collect')->name('samples.collect');

    // ---- bench: department worklists (also the "Results" menu entry and the technician landing)
    Route::get('/results', [SampleController::class, 'worklist'])->middleware('permission:results.view')->name('results');
    Route::get('/worklist', [SampleController::class, 'worklist'])->middleware('permission:results.view')->name('results.worklist');
    Route::get('/approvals/queue', fn () => Inertia::render('Lab/ApprovalQueue'))->middleware('permission:results.verify|results.approve|imaging.verify|imaging.approve')->name('results.approvals');

    // ---- reports desk (list is JSON at /reports/list; detail page lives under /reports/view so it never clashes with the uuid JSON routes)
    Route::get('/reports', fn () => Inertia::render('Lab/Reports/Index'))->middleware('permission:reports.view')->name('reports');
    Route::get('/reports/view/{labReport}', fn (string $labReport) => Inertia::render('Lab/Reports/Show', ['reportId' => $labReport]))->whereUuid('labReport')->middleware('permission:reports.view')->name('reports.page');

    Route::get('/lab/analyzer/parameters', [AnalyzerController::class, 'parameters'])->middleware('permission:analyzer.review')->name('lab.analyzer.parameters');

    // ---- home collection visits (phlebotomist list + outcomes)
    Route::prefix('lab/home-visits')->name('lab.home-visits.')->group(function () {
        Route::get('/', [HomeVisitController::class, 'index'])->name('index');
        Route::post('/{visit}/start', [HomeVisitController::class, 'start'])->whereUuid('visit')->name('start');
        Route::post('/{visit}/complete', [HomeVisitController::class, 'complete'])->whereUuid('visit')->name('complete');
        Route::post('/{visit}/fail', [HomeVisitController::class, 'fail'])->whereUuid('visit')->name('fail');
    });
});
