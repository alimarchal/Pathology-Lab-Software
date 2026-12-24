<?php

/*
| Audit-log viewer (permission audit.view). Included once from routes/web.php.
| Company users see their own company; a platform admin sees the company they entered (ActAsCompany). Read-only.
*/

use App\Http\Controllers\Audit\AuditLogController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', StaffOnly::class, 'permission:audit.view'])->prefix('audit')->name('audit.')->group(function () {
    Route::get('/', [AuditLogController::class, 'page'])->name('index');
    Route::get('/lookups', [AuditLogController::class, 'lookups'])->name('lookups');
    Route::get('/data', [AuditLogController::class, 'data'])->middleware('throttle:120,1,audit.data')->name('data');
    Route::get('/export', [AuditLogController::class, 'export'])->middleware('throttle:6,1,audit.export')->name('export');
    Route::get('/entries/{id}', [AuditLogController::class, 'show'])->whereUuid('id')->name('show');
});
