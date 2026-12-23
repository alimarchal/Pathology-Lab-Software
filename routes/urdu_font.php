<?php

/*
| Settings > Urdu font (self-hosted Google Urdu fonts, company choice + optional personal override). Included once from routes/web.php.
| Opening the page and choosing your own font need only a login; the company choice needs settings.update.
*/

use App\Http\Controllers\Settings\UrduFontController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('settings/urdu-font')->name('settings.urdu-font.')->group(function () {
    Route::get('/', [UrduFontController::class, 'show'])->name('show');
    Route::put('/', [UrduFontController::class, 'updateCompany'])->middleware(['permission:settings.update', 'throttle:30,1,urdu-font.company'])->name('company');
    Route::put('/me', [UrduFontController::class, 'updateMine'])->middleware('throttle:60,1,urdu-font.mine')->name('mine');
});
