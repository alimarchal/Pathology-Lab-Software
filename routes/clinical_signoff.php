<?php

/*
| Settings > Clinical sign-off: how many reference ranges / narrative templates are not clinically reviewed, per department, and the pathologist's
| sign-off (App\Services\Catalog\ClinicalSignoffService). Included once from routes/web.php.
*/

use App\Http\Controllers\Settings\ClinicalSignoffController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->prefix('settings/clinical-signoff')->name('settings.signoff.')->group(function () {
    Route::get('/', [ClinicalSignoffController::class, 'show'])->middleware('permission:catalog.clinical_signoff')->name('show');
    Route::post('/', [ClinicalSignoffController::class, 'sign'])->middleware(['permission:catalog.clinical_signoff', 'throttle:20,1,clinical-signoff.sign'])->name('sign');
    Route::put('/block', [ClinicalSignoffController::class, 'block'])->middleware(['permission:catalog.clinical_signoff', 'throttle:20,1,clinical-signoff.block'])->name('block');
});
