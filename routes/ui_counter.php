<?php

/*
| Counter UI: page routes for patients, orders (New order), billing / cashier / commissions / coupons, plus the small JSON lookups
| those screens need. Included once from routes/web.php. The page routes reuse the Lab controllers (Inertia for browsers, JSON for
| `Accept: application/json`), so `/patients`, `/orders`, `/billing` are the friendly URLs and `/lab/*` stays the data API.
*/

use App\Http\Controllers\Lab\BillingController;
use App\Http\Controllers\Lab\CashierController;
use App\Http\Controllers\Lab\CouponController;
use App\Http\Controllers\Lab\DuesController;
use App\Http\Controllers\Lab\LookupController;
use App\Http\Controllers\Lab\OrderController;
use App\Http\Controllers\Lab\PatientController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    // ---- JSON lookups (typeaheads, patient 360 header)
    Route::prefix('lab')->name('lab.')->group(function () {
        Route::get('lookup/catalog', [LookupController::class, 'catalog'])->name('lookup.catalog');
        Route::get('lookup/popular', [LookupController::class, 'popular'])->name('lookup.popular');
        Route::get('tests/search', [LookupController::class, 'tests'])->name('lookup.tests');
        Route::get('referrers/search', [LookupController::class, 'referrers'])->name('lookup.referrers');
        Route::get('collection-centres/search', [LookupController::class, 'centres'])->name('lookup.centres');
        Route::get('corporate-clients/search', [LookupController::class, 'corporates'])->name('lookup.corporates');
        Route::get('patients/{patient}/summary', [LookupController::class, 'patientSummary'])->whereUuid('patient')->name('patients.summary');
        Route::get('patients/{patient}/repeat-check', [LookupController::class, 'repeatCheck'])->whereUuid('patient')->name('patients.repeat-check');
        Route::get('patients/{patient}/recent-tests', [LookupController::class, 'recentTests'])->whereUuid('patient')->name('patients.recent-tests');
        Route::get('patients/{patient}/previous-result/{test}', [LookupController::class, 'previousResult'])->whereUuid(['patient', 'test'])->name('patients.previous-result');

        Route::get('coupons', [CouponController::class, 'index'])->name('coupons.index');
        Route::post('coupons', [CouponController::class, 'store'])->name('coupons.store');
        Route::get('coupons/{coupon}', [CouponController::class, 'show'])->whereUuid('coupon')->name('coupons.show');
        Route::match(['put', 'patch'], 'coupons/{coupon}', [CouponController::class, 'update'])->whereUuid('coupon')->name('coupons.update');
        Route::get('discounts', [CouponController::class, 'discounts'])->name('discounts.index');
    });

    // ---- patients
    Route::get('/patients', [PatientController::class, 'index'])->middleware('permission:patients.view')->name('patients');
    Route::get('/patients/create', fn () => Inertia::render('Lab/Patients/Edit', ['patientId' => null]))->middleware('permission:patients.create')->name('patients.create');
    Route::get('/patients/{patient}', [PatientController::class, 'show'])->whereUuid('patient')->middleware('permission:patients.view')->name('patients.show');
    Route::get('/patients/{patient}/edit', fn (string $patient) => Inertia::render('Lab/Patients/Edit', ['patientId' => $patient]))->whereUuid('patient')->middleware('permission:patients.update')->name('patients.edit');

    // ---- orders (New order is the receptionist's landing screen)
    Route::get('/orders', [OrderController::class, 'index'])->middleware('permission:orders.view')->name('orders');
    Route::get('/orders/create', fn () => Inertia::render('Lab/Orders/Create'))->middleware('permission:orders.create')->name('orders.create');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->whereUuid('order')->middleware('permission:orders.view')->name('orders.show');

    // ---- billing / cashier
    Route::prefix('billing')->group(function () {
        Route::get('/', [BillingController::class, 'invoices'])->middleware('permission:invoices.view')->name('billing');
        Route::get('/invoices/{invoice}', [BillingController::class, 'showInvoice'])->whereUuid('invoice')->middleware('permission:invoices.view')->name('billing.invoices.show');
        Route::get('/dues', [DuesController::class, 'index'])->middleware('permission:invoices.view')->name('billing.dues');
        Route::get('/approvals', [BillingController::class, 'approvalsIndex'])->name('billing.approvals');
        Route::get('/shifts', [CashierController::class, 'shifts'])->name('shifts.index');
        Route::get('/day-close', fn () => Inertia::render('Lab/Cashier/DayClose'))->middleware('permission:shifts.view_all')->name('billing.day-close');
        Route::get('/commissions', [CashierController::class, 'commissions'])->name('billing.commissions');
        Route::get('/payouts', [CashierController::class, 'payouts'])->name('billing.payouts');
        Route::get('/coupons', [CouponController::class, 'index'])->name('billing.coupons');
        Route::get('/discounts', [CouponController::class, 'discounts'])->name('billing.discounts');
    });
});
