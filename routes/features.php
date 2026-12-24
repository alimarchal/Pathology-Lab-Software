<?php

/*
| Settings > Features: the owner's switches for optional parts of the product (see App\Support\Access\Features). Included once from routes/web.php.
*/

use App\Http\Controllers\Settings\FeatureController;
use App\Http\Controllers\Settings\SampleNumberingController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->prefix('settings/features')->name('settings.features.')->group(function () {
    Route::get('/', [FeatureController::class, 'show'])->middleware('permission:settings.update')->name('show');
    Route::put('/', [FeatureController::class, 'update'])->middleware(['permission:settings.update', 'throttle:30,1,features.update'])->name('update');
});

// Settings > Sample numbering: how tubes get their number (auto / scan / both), per company with a per-branch override.
Route::middleware(['auth', StaffOnly::class])->prefix('settings/sample-numbering')->name('settings.sample-numbering.')->group(function () {
    Route::get('/', [SampleNumberingController::class, 'show'])->middleware('permission:settings.update')->name('show');
    Route::put('/', [SampleNumberingController::class, 'update'])->middleware(['permission:settings.update', 'throttle:30,1'])->name('update');
    Route::post('/preview', [SampleNumberingController::class, 'preview'])->middleware(['permission:settings.update', 'throttle:120,1'])->name('preview');
    Route::delete('/', [SampleNumberingController::class, 'destroy'])->middleware(['permission:settings.update', 'throttle:30,1'])->name('destroy');
});
