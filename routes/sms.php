<?php

/*
| Settings > SMS gateway (sender id, texts, test send, opt-out list). Included once from routes/web.php.
| The gateway URL and keys are .env-only (config/sms.php); nothing secret is ever returned.
*/

use App\Http\Controllers\Integrations\SmsController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->prefix('settings/integrations/sms')->name('integrations.sms.')->group(function () {
    Route::get('/', [SmsController::class, 'page'])->middleware('permission:settings.view')->name('index');
    Route::get('/status', [SmsController::class, 'status'])->middleware('permission:settings.view')->name('status');
    Route::put('/', [SmsController::class, 'update'])->middleware('permission:settings.update')->name('update');
    Route::post('/test', [SmsController::class, 'test'])->middleware(['permission:settings.update', 'throttle:10,1,sms-test'])->name('test');
    Route::post('/opt-outs', [SmsController::class, 'addOptOut'])->middleware('permission:settings.update')->name('opt-outs.store');
    Route::delete('/opt-outs/{id}', [SmsController::class, 'removeOptOut'])->whereUuid('id')->middleware('permission:settings.update')->name('opt-outs.destroy');
});
