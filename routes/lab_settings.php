<?php

/*
| The three everyday settings pages: General, Approval & signatures, Printing (LabSettingsController). Included once from routes/web.php.
*/

use App\Http\Controllers\Settings\LabSettingsController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->prefix('settings')->name('settings.')->controller(LabSettingsController::class)->group(function () {
    Route::get('/general', 'general')->middleware('permission:settings.update')->name('general.show');
    Route::put('/general', 'updateGeneral')->middleware(['permission:settings.update', 'throttle:30,1,lab-settings.general.update'])->name('general.update');

    // a pathologist opens this page for their own signature; only workflow.manage changes who may approve
    Route::get('/approval', 'results')->middleware('permission:settings.update|workflow.manage|reports.sign')->name('results.show');
    Route::put('/approval', 'updateResults')->middleware(['permission:workflow.manage', 'throttle:30,1,lab-settings.results.update'])->name('results.update');

    Route::get('/printing', 'printing')->middleware('permission:settings.update')->name('printing.show');
    Route::put('/printing', 'updatePrinting')->middleware(['permission:settings.update', 'throttle:30,1,lab-settings.printing.update'])->name('printing.update');
});
