<?php

/*
| MIS report library (/mis): hub, report screen, JSON data and CSV export. Included once from routes/web.php.
| Access: reports.view or analytics.view for operational reports; money reports also need analytics.financial (checked per report in MisController).
*/

use App\Http\Controllers\Mis\MisController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class, 'permission:reports.view|analytics.view'])->prefix('mis')->name('mis.')->group(function () {
    Route::get('/', [MisController::class, 'index'])->name('index');
    Route::get('/{key}', [MisController::class, 'show'])->where('key', '[a-z-]+')->name('show');
    Route::get('/{key}/data', [MisController::class, 'data'])->where('key', '[a-z-]+')->middleware('throttle:90,1,mis.data')->name('data');
    Route::get('/{key}/export', [MisController::class, 'export'])->where('key', '[a-z-]+')->middleware('throttle:10,1,mis.export')->name('export');
});
