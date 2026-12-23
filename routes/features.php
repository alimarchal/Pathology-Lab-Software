<?php

/*
| Settings > Features: the owner's switches for optional parts of the product (see App\Support\Access\Features). Included once from routes/web.php.
*/

use App\Http\Controllers\Settings\FeatureController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->prefix('settings/features')->name('settings.features.')->group(function () {
    Route::get('/', [FeatureController::class, 'show'])->middleware('permission:settings.update')->name('show');
    Route::put('/', [FeatureController::class, 'update'])->middleware(['permission:settings.update', 'throttle:30,1,features.update'])->name('update');
});
