<?php

/*
| Back-office screens (Inertia pages): dashboard, settings hub, catalog, masters, instruments, inventory, QC, branding.
| Pages carry only the permission to open them; data comes from /admin/api/* (routes/admin.php) and the existing /access, /branding endpoints.
*/

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\PagesController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'page'])->middleware('permission:dashboard.view')->name('dashboard');
    Route::get('/settings', [PagesController::class, 'settings'])->middleware('permission:settings.view')->name('settings');

    Route::get('/catalog', [PagesController::class, 'tests'])->middleware('permission:tests.view')->name('catalog');
    Route::get('/catalog/tests/{test}', [PagesController::class, 'test'])->whereUuid('test')->middleware('permission:tests.view')->name('catalog.tests.show');
    Route::get('/catalog/review', [PagesController::class, 'review'])->middleware('permission:tests.view')->name('catalog.review');
    Route::get('/catalog/packages', [PagesController::class, 'packages'])->middleware('permission:packages.view')->name('catalog.packages');
    Route::get('/catalog/narrative-templates', [PagesController::class, 'narrative'])->middleware('permission:narrative_templates.view')->name('catalog.narrative');
    Route::get('/catalog/workflow', [PagesController::class, 'workflow'])->middleware('permission:workflow.manage')->name('catalog.workflow');
    Route::get('/catalog/price-lists', [PagesController::class, 'priceLists'])->middleware('permission:price_lists.view')->name('catalog.price-lists');

    Route::get('/masters', [PagesController::class, 'masters'])->middleware('permission:masters.view')->name('masters');
    Route::get('/masters/{master}', [PagesController::class, 'master'])->where('master', '[a-z-]+')->name('masters.show');

    Route::get('/instruments', [PagesController::class, 'instruments'])->middleware('permission:instruments.view')->name('instruments');
    Route::get('/instruments/{instrument}', [PagesController::class, 'instrument'])->whereUuid('instrument')->middleware('permission:instruments.view')->name('instruments.show');

    Route::get('/inventory', [PagesController::class, 'inventory'])->middleware('permission:items.view|stock.view')->name('inventory');
    Route::get('/inventory/purchase-orders', [PagesController::class, 'purchaseOrders'])->middleware('permission:purchase_orders.view')->name('inventory.purchase-orders');
    Route::get('/inventory/batches', [PagesController::class, 'batches'])->middleware('permission:stock.view')->name('inventory.batches');
    Route::get('/inventory/movements', [PagesController::class, 'movements'])->middleware('permission:stock.view')->name('inventory.movements');

    Route::get('/qc', [PagesController::class, 'qc'])->middleware('permission:qc.view')->name('qc');
    Route::get('/branding', [PagesController::class, 'branding'])->middleware('permission:branding.view')->name('branding');
});
