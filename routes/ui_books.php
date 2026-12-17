<?php

/*
| Accounting screens (Inertia pages) under /books. The JSON API they call lives under /accounting (routes/accounting.php).
| A page only needs the permission to open it; the API re-checks everything, including the branch scope.
*/

use App\Http\Controllers\Accounting\BooksController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('books')->name('books.')->group(function () {
    Route::get('/', [BooksController::class, 'overview'])->middleware('permission:accounting.view')->name('overview');
    Route::get('accounts', [BooksController::class, 'accounts'])->middleware('permission:accounting.view')->name('accounts');
    Route::get('journal', [BooksController::class, 'journal'])->middleware('permission:accounting.view')->name('journal');
    Route::get('journal/new', [BooksController::class, 'journalNew'])->middleware('permission:accounting.journal_create')->name('journal.new');
    Route::get('journal/{entry}', [BooksController::class, 'journalShow'])->whereUuid('entry')->middleware('permission:accounting.view')->name('journal.show');
    Route::get('journal/{entry}/edit', [BooksController::class, 'journalEdit'])->whereUuid('entry')->middleware('permission:accounting.journal_create')->name('journal.edit');
    Route::get('ledger', [BooksController::class, 'ledger'])->middleware('permission:accounting.reports')->name('ledger');
    Route::get('periods', [BooksController::class, 'periods'])->middleware('permission:accounting.view')->name('periods');
    Route::get('reports', [BooksController::class, 'reports'])->middleware('permission:accounting.reports')->name('reports');
    Route::get('reports/{report}', [BooksController::class, 'report'])->where('report', '[a-z-]+')->middleware('permission:accounting.reports')->name('reports.show');
    Route::get('banks', [BooksController::class, 'banks'])->middleware('permission:accounting.view')->name('banks');
    Route::get('banks/payments', [BooksController::class, 'payments'])->middleware('permission:accounting.view')->name('payments');
    Route::get('periods/integrity', [BooksController::class, 'integrity'])->middleware('permission:accounting.ledger_verify')->name('integrity');
});
