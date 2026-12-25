<?php

/*
| Double-entry accounting API (addendum section 22). Included once from routes/web.php (web group: session, CSRF, tenant).
| JSON only; every route is permission-gated by a policy or an accounting.* permission. Contracts: docs/api/accounting-contracts.md
*/

use App\Http\Controllers\Accounting\AccountController;
use App\Http\Controllers\Accounting\AccountingController;
use App\Http\Controllers\Accounting\BankAccountController;
use App\Http\Controllers\Accounting\JournalEntryController;
use App\Http\Controllers\Accounting\PartyPaymentController;
use App\Http\Controllers\Accounting\PeriodController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('accounting')->name('accounting.')->group(function () {
    Route::get('/', [AccountingController::class, 'overview'])->name('overview');

    Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::post('accounts', [AccountController::class, 'store'])->middleware('throttle:60,1,accounting.accounts.store')->name('accounts.store');
    Route::get('accounts/{account}', [AccountController::class, 'show'])->whereUuid('account')->name('accounts.show');
    Route::match(['put', 'patch'], 'accounts/{account}', [AccountController::class, 'update'])->whereUuid('account')->name('accounts.update');
    Route::get('roles', [AccountController::class, 'roles'])->name('roles.index');
    Route::put('roles', [AccountController::class, 'mapRole'])->middleware('throttle:30,1,accounting.roles.map')->name('roles.map');

    Route::get('periods', [PeriodController::class, 'index'])->name('periods.index');
    Route::post('periods/{period}/close', [PeriodController::class, 'close'])->whereUuid('period')->middleware('throttle:30,1,accounting.periods.close')->name('periods.close');
    Route::post('periods/{period}/reopen', [PeriodController::class, 'reopen'])->whereUuid('period')->middleware('throttle:30,1,accounting.periods.reopen')->name('periods.reopen');
    Route::post('periods/{period}/lock', [PeriodController::class, 'lock'])->whereUuid('period')->middleware('throttle:30,1,accounting.periods.lock')->name('periods.lock');

    Route::post('periods/{period}/requests', [PeriodController::class, 'ask'])->whereUuid('period')->middleware('throttle:20,1,accounting.periods.ask')->name('periods.ask');
    Route::get('period-requests', [PeriodController::class, 'requests'])->name('period-requests.index');
    Route::post('period-requests/{ask}/decline', [PeriodController::class, 'decline'])->whereUuid('ask')->middleware('throttle:30,1,accounting.period-requests.decline')->name('period-requests.decline');

    Route::get('journal-entries', [JournalEntryController::class, 'index'])->name('journal.index');
    Route::post('journal-entries', [JournalEntryController::class, 'store'])->middleware('throttle:60,1,accounting.journal.store')->name('journal.store');
    Route::get('journal-entries/{entry}', [JournalEntryController::class, 'show'])->whereUuid('entry')->name('journal.show');
    Route::match(['put', 'patch'], 'journal-entries/{entry}', [JournalEntryController::class, 'update'])->whereUuid('entry')->name('journal.update');
    Route::delete('journal-entries/{entry}', [JournalEntryController::class, 'destroy'])->whereUuid('entry')->name('journal.destroy');
    Route::post('journal-entries/{entry}/post', [JournalEntryController::class, 'post'])->whereUuid('entry')->middleware('throttle:60,1,accounting.journal.post')->name('journal.post');
    Route::post('journal-entries/{entry}/reverse', [JournalEntryController::class, 'reverse'])->whereUuid('entry')->middleware('throttle:30,1,accounting.journal.reverse')->name('journal.reverse');

    Route::get('party-payments', [PartyPaymentController::class, 'index'])->name('party-payments.index');
    Route::post('party-payments', [PartyPaymentController::class, 'store'])->middleware('throttle:60,1,accounting.party-payments.store')->name('party-payments.store');
    Route::post('party-payments/{payment}/void', [PartyPaymentController::class, 'void'])->whereUuid('payment')->middleware('throttle:30,1,accounting.party-payments.void')->name('party-payments.void');

    Route::get('bank-accounts', [BankAccountController::class, 'index'])->name('banks.index');
    Route::post('bank-accounts', [BankAccountController::class, 'store'])->middleware('throttle:30,1,accounting.banks.store')->name('banks.store');
    Route::match(['put', 'patch'], 'bank-accounts/{bank}', [BankAccountController::class, 'update'])->whereUuid('bank')->name('banks.update');
    Route::get('bank-accounts/{bank}/unreconciled', [BankAccountController::class, 'unreconciled'])->whereUuid('bank')->name('banks.unreconciled');
    Route::get('bank-accounts/{bank}/reconciliations', [BankAccountController::class, 'reconciliations'])->whereUuid('bank')->name('banks.reconciliations');
    Route::post('bank-accounts/{bank}/reconcile', [BankAccountController::class, 'reconcile'])->whereUuid('bank')->middleware('throttle:30,1,accounting.banks.reconcile')->name('banks.reconcile');

    Route::get('reports', [AccountingController::class, 'reports'])->name('reports.index');
    Route::get('reports/{report}', [AccountingController::class, 'report'])->middleware('throttle:60,1,accounting.reports.show')->name('reports.show');
    Route::get('ledger/verify', [AccountingController::class, 'verify'])->middleware('throttle:10,1,accounting.ledger.verify')->name('ledger.verify');
});
