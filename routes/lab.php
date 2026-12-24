<?php

/*
| Lab operations: patients, orders, billing, samples, results, narrative reports, analyzer, notifications.
| Included once from routes/web.php (web group: session, CSRF, tenant). Every route is permission-gated by a policy in the controller
| (and `auth` here); pages answer Inertia for browsers and JSON for `Accept: application/json`. Contracts: docs/api/lab-contracts.md
*/

use App\Http\Controllers\Lab\AnalyzerController;
use App\Http\Controllers\Lab\BillingController;
use App\Http\Controllers\Lab\CashierController;
use App\Http\Controllers\Lab\DuesController;
use App\Http\Controllers\Lab\NarrativeController;
use App\Http\Controllers\Lab\NotificationController;
use App\Http\Controllers\Lab\OrderController;
use App\Http\Controllers\Lab\PatientController;
use App\Http\Controllers\Lab\ResultController;
use App\Http\Controllers\Lab\SampleController;
use App\Http\Controllers\Lab\SampleTransferController;
use App\Http\Middleware\EnsurePasswordIsCurrent;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\VerifyAnalyzerSignature;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// Instrument gateway: HMAC-signed machine endpoint. No session, no CSRF, no cookies; it authenticates with the instrument's key.
Route::post('/api/v1/analyzer/messages', [AnalyzerController::class, 'receive'])
    ->middleware(VerifyAnalyzerSignature::class)
    ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, ValidateCsrfToken::class, PreventRequestForgery::class, ResolveTenant::class, EnsurePasswordIsCurrent::class, HandleInertiaRequests::class])
    ->name('api.v1.analyzer.messages');

if (config('lab.realtime')) {
    Broadcast::channel('company.{companyId}.user.{userId}', fn ($user, $companyId, $userId) => (string) $user->company_id === $companyId && (string) $user->getKey() === $userId);
}

Route::middleware('auth')->prefix('lab')->name('lab.')->group(function () {
    // ---- patients
    Route::get('patients', [PatientController::class, 'index'])->name('patients.index');
    Route::get('patients/search', [PatientController::class, 'search'])->name('patients.search');
    Route::post('patients/check-duplicates', [PatientController::class, 'checkDuplicates'])->name('patients.check-duplicates');
    Route::post('patients', [PatientController::class, 'store'])->name('patients.store');
    Route::get('patients/{patient}', [PatientController::class, 'show'])->whereUuid('patient')->name('patients.show');
    Route::match(['put', 'patch'], 'patients/{patient}', [PatientController::class, 'update'])->whereUuid('patient')->name('patients.update');
    Route::post('patients/{patient}/merge', [PatientController::class, 'merge'])->whereUuid('patient')->name('patients.merge');
    Route::get('patients/{patient}/family', [PatientController::class, 'family'])->whereUuid('patient')->name('patients.family');
    Route::post('patients/{patient}/family', [PatientController::class, 'addFamilyMember'])->whereUuid('patient')->name('patients.family.store');
    Route::match(['put', 'patch'], 'patients/{patient}/household', [PatientController::class, 'updateMembership'])->whereUuid('patient')->name('patients.household.update');
    Route::get('patients/{patient}/timeline', [PatientController::class, 'timeline'])->whereUuid('patient')->name('patients.timeline');

    // ---- orders
    Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
    Route::post('orders/quote', [OrderController::class, 'quote'])->name('orders.quote');
    Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('orders/{order}', [OrderController::class, 'show'])->whereUuid('order')->name('orders.show');
    Route::match(['put', 'patch'], 'orders/{order}', [OrderController::class, 'update'])->whereUuid('order')->name('orders.update');
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->whereUuid('order')->name('orders.cancel');
    Route::post('orders/{order}/items/{item}/cancel', [OrderController::class, 'cancelItem'])->whereUuid(['order', 'item'])->name('orders.items.cancel');
    Route::get('orders/{order}/receipt', [OrderController::class, 'receipt'])->whereUuid('order')->name('orders.receipt');

    // ---- billing
    Route::get('invoices', [BillingController::class, 'invoices'])->name('invoices.index');
    Route::get('invoices/{invoice}', [BillingController::class, 'showInvoice'])->whereUuid('invoice')->name('invoices.show');
    Route::post('invoices/{invoice}/payments', [BillingController::class, 'pay'])->whereUuid('invoice')->name('invoices.pay');
    Route::post('invoices/{invoice}/waive', [BillingController::class, 'waive'])->whereUuid('invoice')->name('invoices.waive');
    Route::post('invoices/{invoice}/discount', [BillingController::class, 'discount'])->whereUuid('invoice')->name('invoices.discount');
    Route::get('discount-types', [BillingController::class, 'discountTypes'])->name('discount-types');
    Route::post('dues/{patient}/collect', [DuesController::class, 'collect'])->whereUuid('patient')->middleware('permission:payments.create')->name('dues.collect');
    Route::get('dues/{patient}', [DuesController::class, 'show'])->whereUuid('patient')->middleware('permission:invoices.view')->name('dues.show');
    Route::post('dues/{patient}/follow-up', [DuesController::class, 'followUp'])->whereUuid('patient')->middleware('permission:payments.create')->name('dues.follow-up');
    Route::post('dues/{patient}/remind', [DuesController::class, 'remind'])->whereUuid('patient')->middleware(['permission:payments.create', 'throttle:30,1,dues.remind'])->name('dues.remind');
    Route::get('approvals', [BillingController::class, 'approvalsIndex'])->name('approvals.index');
    Route::post('approvals', [BillingController::class, 'openApproval'])->name('approvals.store');
    Route::post('approvals/{approval}/approve', [BillingController::class, 'approve'])->whereUuid('approval')->name('approvals.approve');
    Route::post('approvals/{approval}/reject', [BillingController::class, 'reject'])->whereUuid('approval')->name('approvals.reject');
    Route::post('approvals/{approval}/cancel', [BillingController::class, 'cancelApproval'])->whereUuid('approval')->name('approvals.cancel');

    // ---- cashier shifts, day close, commissions
    Route::get('shifts', [CashierController::class, 'shifts'])->name('shifts.index');
    Route::get('shifts/current', [CashierController::class, 'current'])->name('shifts.current');
    Route::post('shifts/open', [CashierController::class, 'open'])->name('shifts.open');
    Route::post('shifts/{shift}/close', [CashierController::class, 'close'])->whereUuid('shift')->name('shifts.close');
    Route::get('shifts/{shift}/summary', [CashierController::class, 'summary'])->whereUuid('shift')->name('shifts.summary');
    Route::get('day-close', [CashierController::class, 'dayClose'])->name('day-close');
    Route::get('commissions', [CashierController::class, 'commissions'])->name('commissions.index');
    Route::get('commissions/payouts', [CashierController::class, 'payouts'])->name('commissions.payouts');
    Route::get('commissions/payout-preview', [CashierController::class, 'payoutPreview'])->name('commissions.payout-preview');
    Route::post('commissions/payouts', [CashierController::class, 'payout'])->name('commissions.payout');

    // ---- samples and worklists
    Route::get('samples', [SampleController::class, 'index'])->name('samples.index');
    Route::get('samples/barcode/{barcode}', [SampleController::class, 'lookup'])->where('barcode', '[A-Za-z0-9\-_.]{3,40}')->name('samples.lookup');
    Route::get('samples/scan', [SampleController::class, 'scan'])->name('samples.scan');
    Route::post('samples/{sample}/barcode', [SampleController::class, 'changeBarcode'])->whereUuid('sample')->name('samples.barcode');
    Route::post('samples/receive-bulk', [SampleController::class, 'bulkReceive'])->name('samples.receive-bulk');
    Route::post('samples/{sample}/collect', [SampleController::class, 'collect'])->whereUuid('sample')->name('samples.collect');
    Route::post('samples/{sample}/receive', [SampleController::class, 'receive'])->whereUuid('sample')->name('samples.receive');
    Route::post('samples/{sample}/reject', [SampleController::class, 'reject'])->whereUuid('sample')->name('samples.reject');
    Route::get('worklist', [SampleController::class, 'worklist'])->name('worklist');

    // ---- branch-to-branch sample transfers (referral inside one company)
    Route::get('transfers', [SampleTransferController::class, 'index'])->middleware('permission:samples.transfer|samples.receive_transfer')->name('transfers.index');
    // POST, not GET: a scan is a lookup by body (barcodes stay out of URLs / logs) and an unknown or foreign code is a normal 200 answer with a block reason
    Route::post('transfers/lookup', [SampleTransferController::class, 'lookup'])->middleware(['permission:samples.transfer|samples.receive_transfer', 'throttle:120,1,lab.transfers.lookup'])->name('transfers.lookup');
    Route::post('transfers', [SampleTransferController::class, 'store'])->middleware('permission:samples.transfer')->name('transfers.store');
    Route::post('transfers/receive', [SampleTransferController::class, 'receive'])->middleware(['permission:samples.receive_transfer', 'throttle:60,1,lab.transfers.receive'])->name('transfers.receive');
    Route::get('transfers/manifests/{manifest}', [SampleTransferController::class, 'manifest'])->where('manifest', '[A-Za-z0-9\-]{3,40}')->middleware('permission:samples.transfer|samples.receive_transfer')->name('transfers.manifest');
    Route::get('transfers/manifests/{manifest}/pdf', [SampleTransferController::class, 'manifestPdf'])->where('manifest', '[A-Za-z0-9\-]{3,40}')->middleware('permission:samples.transfer|samples.receive_transfer')->name('transfers.manifest.pdf');
    Route::post('transfers/manifests/{manifest}/dispatch', [SampleTransferController::class, 'dispatchManifest'])->where('manifest', '[A-Za-z0-9\-]{3,40}')->middleware('permission:samples.transfer')->name('transfers.manifest.dispatch');
    Route::post('transfers/manifests/{manifest}/cancel', [SampleTransferController::class, 'cancelManifest'])->where('manifest', '[A-Za-z0-9\-]{3,40}')->middleware('permission:samples.transfer')->name('transfers.manifest.cancel');
    Route::post('transfers/{transfer}/cancel', [SampleTransferController::class, 'cancel'])->whereUuid('transfer')->middleware('permission:samples.transfer')->name('transfers.cancel');
    Route::post('transfers/{transfer}/reject', [SampleTransferController::class, 'reject'])->whereUuid('transfer')->middleware('permission:samples.receive_transfer')->name('transfers.reject');

    // ---- results (sheet of one order)
    Route::get('results', [ResultController::class, 'index'])->name('results.index');
    Route::get('orders/{order}/results', [ResultController::class, 'show'])->whereUuid('order')->name('results.show');
    Route::post('orders/{order}/results/prefill', [ResultController::class, 'prefill'])->whereUuid('order')->name('results.prefill');
    Route::post('orders/{order}/results/evaluate', [ResultController::class, 'evaluate'])->whereUuid('order')->name('results.evaluate');
    Route::post('orders/{order}/results', [ResultController::class, 'save'])->whereUuid('order')->name('results.save');
    Route::post('orders/{order}/results/items/{item}/confirm', [ResultController::class, 'confirmSection'])->whereUuid(['order', 'item'])->name('results.confirm');
    Route::post('orders/{order}/results/items/{item}/all-normal', [ResultController::class, 'allNormal'])->whereUuid(['order', 'item'])->name('results.all-normal');
    Route::put('orders/{order}/results/items/{item}/parameters/{parameter}/not-performed', [ResultController::class, 'notPerformed'])->whereUuid(['order', 'item', 'parameter'])->name('results.not-performed');
    Route::post('orders/{order}/results/verify', [ResultController::class, 'verify'])->whereUuid('order')->name('results.verify');
    Route::post('orders/{order}/results/approve', [ResultController::class, 'approve'])->whereUuid('order')->name('results.approve');
    Route::post('results/{result}/critical-call', [ResultController::class, 'criticalCall'])->whereUuid('result')->name('results.critical-call');
    Route::post('results/{result}/amend', [ResultController::class, 'amend'])->whereUuid('result')->name('results.amend');
    Route::get('results/{result}/amendments', [ResultController::class, 'amendments'])->whereUuid('result')->name('results.amendments');
    Route::post('amendments/{amendment}/approve', [ResultController::class, 'approveAmendment'])->whereUuid('amendment')->name('amendments.approve');

    // ---- narrative / imaging reports (one per order line)
    Route::get('narrative/{item}', [NarrativeController::class, 'show'])->whereUuid('item')->name('narrative.show');
    Route::put('narrative/{item}', [NarrativeController::class, 'save'])->whereUuid('item')->name('narrative.save');
    Route::post('narrative/{item}/submit', [NarrativeController::class, 'submit'])->whereUuid('item')->name('narrative.submit');
    Route::post('narrative/{item}/confirm-all', [NarrativeController::class, 'confirmAll'])->whereUuid('item')->name('narrative.confirm-all');
    Route::post('narrative/{item}/sections/{key}/confirm', [NarrativeController::class, 'confirmSection'])->whereUuid('item')->where('key', '[a-z0-9_]+')->name('narrative.confirm-section');
    Route::post('narrative/{item}/normal-impression', [NarrativeController::class, 'normalImpression'])->whereUuid('item')->name('narrative.normal-impression');
    Route::post('narrative/{item}/verify', [NarrativeController::class, 'verify'])->whereUuid('item')->name('narrative.verify');
    Route::post('narrative/{item}/approve', [NarrativeController::class, 'approve'])->whereUuid('item')->name('narrative.approve');
    Route::post('narrative/{item}/critical-call', [NarrativeController::class, 'criticalCall'])->whereUuid('item')->name('narrative.critical-call');
    Route::post('narrative/{item}/amend', [NarrativeController::class, 'amend'])->whereUuid('item')->name('narrative.amend');
    Route::post('narrative/{item}/images', [NarrativeController::class, 'attach'])->whereUuid('item')->name('narrative.images');

    // ---- analyzer review
    Route::get('analyzer/messages', [AnalyzerController::class, 'messages'])->name('analyzer.messages');
    Route::get('analyzer/queue', [AnalyzerController::class, 'queue'])->name('analyzer.queue');
    Route::post('analyzer/queue/{item}/accept', [AnalyzerController::class, 'accept'])->whereUuid('item')->name('analyzer.accept');
    Route::post('analyzer/queue/{item}/reject', [AnalyzerController::class, 'reject'])->whereUuid('item')->name('analyzer.reject');
    Route::post('analyzer/import-csv', [AnalyzerController::class, 'importCsv'])->name('analyzer.import-csv');
    Route::get('analyzer/messages/{message}', [AnalyzerController::class, 'message'])->whereUuid('message')->name('analyzer.message');
    Route::post('analyzer/messages/{message}/reprocess', [AnalyzerController::class, 'reprocess'])->whereUuid('message')->name('analyzer.reprocess');
    Route::get('analyzer/images', [AnalyzerController::class, 'images'])->name('analyzer.images');
    Route::match(['put', 'patch'], 'analyzer/images/{image}', [AnalyzerController::class, 'updateImage'])->whereUuid('image')->name('analyzer.images.update');
    Route::delete('analyzer/images/{image}', [AnalyzerController::class, 'destroyImage'])->whereUuid('image')->name('analyzer.images.destroy');
    Route::get('analyzer/order-lookup', [AnalyzerController::class, 'orderLookup'])->name('analyzer.order-lookup');
    Route::post('results/conflicts/{conflict}/resolve', [AnalyzerController::class, 'resolveConflict'])->whereUuid('conflict')->name('results.conflicts.resolve');

    // ---- notifications (bell)
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/unread-count', [NotificationController::class, 'unread'])->name('notifications.unread');
    Route::post('notifications/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::get('notifications/preferences', [NotificationController::class, 'preferences'])->name('notifications.preferences');
    Route::put('notifications/preferences', [NotificationController::class, 'savePreferences'])->name('notifications.preferences.save');
});
