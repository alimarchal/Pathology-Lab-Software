<?php

/*
| Appointments and booking (addendum 24). Included once from routes/web.php. Staff routes are permission-gated by AppointmentPolicy inside the
| controllers (plus `permission:` middleware for the page routes); pages answer Inertia for browsers and JSON for `Accept: application/json`.
| Public routes (no login) are signed + rate limited. Contract: docs/api/appointment-contracts.md
*/

use App\Http\Controllers\Appointments\AppointmentController;
use App\Http\Controllers\Appointments\AppointmentSettingsController;
use App\Http\Controllers\Appointments\PublicAppointmentController;
use App\Http\Middleware\Reports\StaffOnly;
use Illuminate\Support\Facades\Route;

// ---- public: manage one booking through its signed link ------------------------------------------------------------------------
Route::prefix('a/{appointment}')->whereUuid('appointment')->name('public.appointments.')->middleware('throttle:public-appointments')->group(function () {
    Route::get('/', [PublicAppointmentController::class, 'show'])->middleware('signed')->name('show');
    Route::get('/slots', [PublicAppointmentController::class, 'slots'])->middleware('signed:date')->name('slots');
    Route::post('/reschedule', [PublicAppointmentController::class, 'reschedule'])->middleware('signed')->name('reschedule');
    Route::post('/cancel', [PublicAppointmentController::class, 'cancel'])->middleware('signed')->name('cancel');
});

// ---- public: optional per-branch booking page (off by default; signed link carries the link version, honeypot, tighter limit on POST) ----
Route::prefix('book/{branch}')->whereUuid('branch')->name('public.booking.')->middleware('throttle:public-appointments')->group(function () {
    Route::get('/', [PublicAppointmentController::class, 'bookingPage'])->middleware('signed')->name('show');
    Route::get('/slots', [PublicAppointmentController::class, 'bookingSlots'])->middleware('signed:date,type')->name('slots');
    Route::post('/', [PublicAppointmentController::class, 'bookingStore'])->middleware(['signed', 'throttle:public-booking'])->name('store');
});

Route::middleware(['auth', StaffOnly::class])->group(function () {
    // ---- pages
    Route::get('/appointments', [AppointmentController::class, 'index'])->middleware('permission:appointments.view')->name('appointments');
    Route::get('/appointments/calendar', [AppointmentController::class, 'calendar'])->middleware('permission:appointments.view')->name('appointments.calendar');
    Route::get('/appointments/route-sheet', [AppointmentController::class, 'routeSheet'])->middleware('permission:appointments.view')->name('appointments.route-sheet');
    Route::get('/appointments/resources', [AppointmentController::class, 'resources'])->middleware('permission:appointments.view')->name('appointments.resources');
    Route::get('/appointments/summary', [AppointmentController::class, 'summary'])->middleware('permission:appointments.view')->name('appointments.summary');
    Route::get('/appointments/availability', [AppointmentController::class, 'availability'])->middleware('permission:appointments.view')->name('appointments.availability');
    Route::get('/appointments/next-free', [AppointmentController::class, 'nextFree'])->middleware('permission:appointments.view')->name('appointments.next-free');
    Route::get('/appointments/{appointment}', [AppointmentController::class, 'show'])->whereUuid('appointment')->middleware('permission:appointments.view')->name('appointments.show');

    // ---- writes
    Route::middleware('throttle:120,1,appointments.pages')->group(function () {
        Route::post('/appointments', [AppointmentController::class, 'store'])->middleware('permission:appointments.create')->name('appointments.store');
        Route::match(['put', 'patch'], '/appointments/{appointment}', [AppointmentController::class, 'update'])->whereUuid('appointment')->middleware('permission:appointments.create')->name('appointments.update');
        Route::post('/appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])->whereUuid('appointment')->middleware('permission:appointments.create')->name('appointments.reschedule');
        Route::post('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->whereUuid('appointment')->middleware('permission:appointments.create')->name('appointments.cancel');
        Route::post('/appointments/{appointment}/advance/refund', [AppointmentController::class, 'refundAdvance'])->whereUuid('appointment')->middleware(['permission:appointments.create', 'permission:payments.create'])->name('appointments.advance.refund');
        Route::post('/appointments/{appointment}/convert', [AppointmentController::class, 'convert'])->whereUuid('appointment')->middleware('permission:appointments.create')->name('appointments.convert');
        Route::post('/appointments/{appointment}/remind', [AppointmentController::class, 'remind'])->whereUuid('appointment')->middleware(['permission:appointments.create', 'throttle:20,1,appointments.appointments.remind'])->name('appointments.remind');
        Route::get('/appointments/{appointment}/message', [AppointmentController::class, 'message'])->whereUuid('appointment')->middleware('permission:appointments.view')->name('appointments.message');
        // confirm | arrive | dispatch | collect | complete | no-show (front desk: appointments.create; a phlebotomist may dispatch / collect: checked in the controller)
        Route::post('/appointments/{appointment}/{action}', [AppointmentController::class, 'progress'])->whereUuid('appointment')->where('action', 'confirm|arrive|dispatch|collect|complete|no-show')->middleware('permission:appointments.view')->name('appointments.progress');
    });

    // ---- Settings > Appointments (appointments.manage)
    Route::prefix('settings/appointments')->name('appointments.settings.')->middleware('permission:appointments.manage')->group(function () {
        Route::get('/', [AppointmentSettingsController::class, 'index'])->name('index');
        Route::put('/', [AppointmentSettingsController::class, 'updateSettings'])->name('update');
        Route::post('/resources', [AppointmentSettingsController::class, 'storeResource'])->name('resources.store');
        Route::match(['put', 'patch'], '/resources/{resource}', [AppointmentSettingsController::class, 'updateResource'])->whereUuid('resource')->name('resources.update');
        Route::delete('/resources/{resource}', [AppointmentSettingsController::class, 'destroyResource'])->whereUuid('resource')->name('resources.destroy');
        Route::put('/schedule', [AppointmentSettingsController::class, 'saveSchedule'])->name('schedule.save');
        Route::post('/blackouts', [AppointmentSettingsController::class, 'storeBlackout'])->name('blackouts.store');
        Route::delete('/blackouts/{blackout}', [AppointmentSettingsController::class, 'destroyBlackout'])->whereUuid('blackout')->name('blackouts.destroy');
    });
});
