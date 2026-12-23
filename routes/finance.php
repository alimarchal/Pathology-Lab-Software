<?php

/*
| Money in / Money out: the simple front of the books for people who are not accountants (Finance group, not Accounting).
| Page + JSON under /finance/money. Any finance.* permission opens it; each entry kind, approval and undo is checked per permission in
| FinanceService, and every query is scoped to the user's company and branches.
*/

use App\Http\Controllers\Finance\MoneyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'permission:finance.view|finance.expense_create|finance.income_create|finance.supplier_pay|finance.client_receive|finance.cash_transfer|finance.expense_approve'])
    ->prefix('finance/money')->group(function () {
        Route::get('/', [MoneyController::class, 'page'])->name('finance.money');
        Route::get('options', [MoneyController::class, 'options'])->name('finance.money.options');
        Route::get('lookup', [MoneyController::class, 'lookup'])->middleware('throttle:120,1,finance.finance.money.lookup')->name('finance.money.lookup');
        Route::get('entries', [MoneyController::class, 'index'])->name('finance.money.entries');
        Route::post('preview', [MoneyController::class, 'preview'])->middleware('throttle:120,1,finance.finance.money.preview')->name('finance.money.preview');
        Route::post('entries', [MoneyController::class, 'store'])->middleware('throttle:60,1,finance.finance.money.store')->name('finance.money.store');
        Route::post('entries/{entry}/approve', [MoneyController::class, 'approve'])->whereUuid('entry')->middleware('throttle:60,1,finance.finance.money.approve')->name('finance.money.approve');
        Route::post('entries/{entry}/reject', [MoneyController::class, 'reject'])->whereUuid('entry')->middleware('throttle:60,1,finance.finance.money.reject')->name('finance.money.reject');
        Route::post('entries/{entry}/reverse', [MoneyController::class, 'reverse'])->whereUuid('entry')->middleware('throttle:30,1,finance.finance.money.reverse')->name('finance.money.reverse');
        Route::post('entries/{entry}/attachment', [MoneyController::class, 'attach'])->whereUuid('entry')->middleware('throttle:upload')->name('finance.money.attach');
        Route::get('entries/{entry}/attachment', [MoneyController::class, 'attachment'])->whereUuid('entry')->middleware('throttle:60,1,finance.finance.money.attachment')->name('finance.money.attachment');
        Route::put('settings', [MoneyController::class, 'settings'])->middleware('throttle:30,1,finance.finance.money.settings')->name('finance.money.settings');
    });
