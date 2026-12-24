<?php

/*
| Settings > Backups. Owner only (permission backups.manage) and only where the person may see every company's data; see BackupController.
| Included once from routes/web.php. The download needs a signed, short-lived link AND a signed-in user: a link alone is not enough.
*/

use App\Http\Controllers\Settings\BackupController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class])->prefix('settings/backups')->name('settings.backups.')->group(function () {
    Route::get('/', [BackupController::class, 'show'])->name('show');
    Route::post('/run', [BackupController::class, 'run'])->middleware('throttle:3,1,backups.run')->name('run');
    Route::post('/{backup}/link', [BackupController::class, 'link'])->whereUuid('backup')->middleware('throttle:20,1,backups.link')->name('link');
    Route::get('/{backup}/download', [BackupController::class, 'download'])->whereUuid('backup')->middleware(['signed:relative', 'throttle:20,1,backups.download'])->name('download');
});
