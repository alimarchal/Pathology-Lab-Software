<?php

/*
| Back-office JSON API: catalog, masters, price lists, instruments, inventory, purchasing, QC, dashboard figures.
| Prefix /admin/api. Every route carries the permission of its action; tenant scope comes from the global scopes (docs/api/admin-contracts.md).
*/

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\InstrumentController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\LookupController;
use App\Http\Controllers\Admin\MachineLibraryController;
use App\Http\Controllers\Admin\MasterController;
use App\Http\Controllers\Admin\MissingPricesController;
use App\Http\Controllers\Admin\NarrativeTemplateController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\ParameterController;
use App\Http\Controllers\Admin\PriceListController;
use App\Http\Controllers\Admin\PurchaseOrderController;
use App\Http\Controllers\Admin\QcController;
use App\Http\Controllers\Admin\RangeImportController;
use App\Http\Controllers\Admin\ReferrerRulesController;
use App\Http\Controllers\Admin\TestController;
use App\Http\Controllers\Admin\WorkflowController;
use App\Support\Admin\Masters;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('admin/api')->name('admin.api.')->group(function () {
    Route::get('dashboard', [DashboardController::class, 'json'])->middleware('permission:dashboard.view')->name('dashboard');
    Route::get('lookups/{name}', LookupController::class)->where('name', '[a-z-]+')->name('lookups');

    // ---- simple masters: one generic controller, one route set per slug (permission per slug) ----------------------------------
    foreach (Masters::all() as $slug => $def) {
        Route::prefix("masters/{$slug}")->name("masters.{$slug}.")->group(function () use ($def, $slug) {
            Route::get('/', [MasterController::class, 'index'])->middleware("permission:{$def->perms['view']}")->name('index')->defaults('master', $slug);
            Route::post('/', [MasterController::class, 'store'])->middleware("permission:{$def->perms['create']}")->name('store')->defaults('master', $slug);
            Route::patch('{id}', [MasterController::class, 'update'])->whereUuid('id')->middleware("permission:{$def->perms['update']}")->name('update')->defaults('master', $slug);
            Route::delete('{id}', [MasterController::class, 'destroy'])->whereUuid('id')->middleware("permission:{$def->perms['delete']}")->name('destroy')->defaults('master', $slug);
        });
    }
    Route::get('referrers/{referrer}/rules', [ReferrerRulesController::class, 'show'])->whereUuid('referrer')->middleware('permission:referrers.view')->name('referrers.rules');
    Route::put('referrers/{referrer}/rules', [ReferrerRulesController::class, 'sync'])->whereUuid('referrer')->middleware('permission:referrers.update')->name('referrers.rules.sync');

    // ---- catalog ---------------------------------------------------------------------------------------------------------------
    Route::prefix('catalog')->name('catalog.')->group(function () {
        Route::get('missing-prices', [MissingPricesController::class, 'index'])->middleware('permission:price_lists.manage')->name('missing-prices.index');
        Route::put('missing-prices/{test}', [MissingPricesController::class, 'update'])->whereUuid('test')->middleware('permission:price_lists.manage')->name('missing-prices.update');
        Route::prefix('ranges')->name('ranges.')->middleware('permission:catalog.ranges_import')->group(function () {
            Route::get('coverage', [RangeImportController::class, 'coverage'])->name('coverage');
            Route::get('template', [RangeImportController::class, 'template'])->name('template');
            Route::get('export', [RangeImportController::class, 'export'])->name('export');
            Route::post('import', [RangeImportController::class, 'import'])->middleware('throttle:upload')->name('import');
        });
        Route::get('tests', [TestController::class, 'index'])->middleware('permission:tests.view')->name('tests.index');
        Route::post('tests', [TestController::class, 'store'])->middleware('permission:tests.create')->name('tests.store');
        Route::get('tests/{test}', [TestController::class, 'show'])->whereUuid('test')->middleware('permission:tests.view')->name('tests.show');
        Route::patch('tests/{test}', [TestController::class, 'update'])->whereUuid('test')->middleware('permission:tests.update')->name('tests.update');
        Route::delete('tests/{test}', [TestController::class, 'destroy'])->whereUuid('test')->middleware('permission:tests.delete')->name('tests.destroy');
        Route::put('tests/{test}/prices', [TestController::class, 'prices'])->whereUuid('test')->middleware('permission:price_lists.manage')->name('tests.prices');
        Route::put('tests/{test}/aliases', [TestController::class, 'aliases'])->whereUuid('test')->middleware('permission:tests.update')->name('tests.aliases');
        Route::put('tests/{test}/consumables', [TestController::class, 'consumables'])->whereUuid('test')->middleware('permission:tests.update')->name('tests.consumables');

        Route::post('tests/{test}/parameters', [ParameterController::class, 'store'])->whereUuid('test')->middleware('permission:tests.update')->name('parameters.store');
        Route::put('tests/{test}/parameters/order', [ParameterController::class, 'reorder'])->whereUuid('test')->middleware('permission:tests.update')->name('parameters.reorder');
        Route::post('tests/{test}/formula-check', [ParameterController::class, 'checkFormula'])->whereUuid('test')->middleware('permission:tests.update')->name('parameters.formula');
        Route::patch('parameters/{parameter}', [ParameterController::class, 'update'])->whereUuid('parameter')->middleware('permission:tests.update')->name('parameters.update');
        Route::delete('parameters/{parameter}', [ParameterController::class, 'destroy'])->whereUuid('parameter')->middleware('permission:tests.update')->name('parameters.destroy');
        Route::put('parameters/{parameter}/options', [ParameterController::class, 'options'])->whereUuid('parameter')->middleware('permission:tests.update')->name('parameters.options');
        Route::post('parameters/{parameter}/ranges', [ParameterController::class, 'storeRange'])->whereUuid('parameter')->middleware('permission:tests.update')->name('ranges.store');
        Route::patch('ranges/{range}', [ParameterController::class, 'updateRange'])->whereUuid('range')->middleware('permission:tests.update')->name('ranges.update');
        Route::delete('ranges/{range}', [ParameterController::class, 'destroyRange'])->whereUuid('range')->middleware('permission:tests.update')->name('ranges.destroy');
        Route::get('review-queue', [ParameterController::class, 'reviewQueue'])->middleware('permission:tests.view')->name('review.index');
        Route::post('review-queue/sign-off', [ParameterController::class, 'signOff'])->middleware('permission:results.approve')->name('review.sign-off');

        Route::get('packages', [PackageController::class, 'index'])->middleware('permission:packages.view')->name('packages.index');
        Route::post('packages', [PackageController::class, 'store'])->middleware('permission:packages.create')->name('packages.store');
        Route::get('packages/{package}', [PackageController::class, 'show'])->whereUuid('package')->middleware('permission:packages.view')->name('packages.show');
        Route::patch('packages/{package}', [PackageController::class, 'update'])->whereUuid('package')->middleware('permission:packages.update')->name('packages.update');
        Route::delete('packages/{package}', [PackageController::class, 'destroy'])->whereUuid('package')->middleware('permission:packages.delete')->name('packages.destroy');

        Route::get('narrative-templates', [NarrativeTemplateController::class, 'index'])->middleware('permission:narrative_templates.view')->name('narrative.index');
        Route::post('narrative-templates', [NarrativeTemplateController::class, 'store'])->middleware('permission:narrative_templates.manage')->name('narrative.store');
        Route::get('narrative-templates/{template}', [NarrativeTemplateController::class, 'show'])->whereUuid('template')->middleware('permission:narrative_templates.view')->name('narrative.show');
        Route::patch('narrative-templates/{template}', [NarrativeTemplateController::class, 'update'])->whereUuid('template')->middleware('permission:narrative_templates.manage')->name('narrative.update');
        Route::delete('narrative-templates/{template}', [NarrativeTemplateController::class, 'destroy'])->whereUuid('template')->middleware('permission:narrative_templates.manage')->name('narrative.destroy');

        Route::get('workflow', [WorkflowController::class, 'index'])->middleware('permission:workflow.manage')->name('workflow.index');
        Route::put('workflow/{department}', [WorkflowController::class, 'update'])->whereUuid('department')->middleware('permission:workflow.manage')->name('workflow.update');
        Route::delete('workflow/{department}', [WorkflowController::class, 'reset'])->whereUuid('department')->middleware('permission:workflow.manage')->name('workflow.reset');

        Route::get('price-lists/{list}/items', [PriceListController::class, 'items'])->whereUuid('list')->middleware('permission:price_lists.view')->name('price-lists.items');
        Route::put('price-lists/{list}/items', [PriceListController::class, 'setItems'])->whereUuid('list')->middleware('permission:price_lists.manage')->name('price-lists.set-items');
        Route::post('price-lists/{list}/copy', [PriceListController::class, 'copy'])->whereUuid('list')->middleware('permission:price_lists.manage')->name('price-lists.copy');
        Route::post('price-lists/{list}/import', [PriceListController::class, 'import'])->whereUuid('list')->middleware(['permission:price_lists.manage', 'throttle:upload'])->name('price-lists.import');
    });

    // ---- instruments & analyzer mapping ---------------------------------------------------------------------------------------
    Route::prefix('instruments')->name('instruments.')->group(function () {
        Route::get('/', [InstrumentController::class, 'index'])->middleware('permission:instruments.view')->name('index');
        Route::post('/', [InstrumentController::class, 'store'])->middleware('permission:instruments.manage')->name('store');
        // machine library + "Add machine" wizard (addendum 27b)
        Route::get('library', [MachineLibraryController::class, 'index'])->middleware('permission:instruments.view')->name('library');
        Route::get('library/facets', [MachineLibraryController::class, 'facets'])->middleware('permission:instruments.view')->name('library.facets');
        Route::get('library/{machine}', [MachineLibraryController::class, 'show'])->whereUuid('machine')->middleware('permission:instruments.view')->name('library.show');
        Route::post('library/{machine}/instruments', [MachineLibraryController::class, 'store'])->whereUuid('machine')->middleware('permission:instruments.manage')->name('library.create');
        Route::get('{instrument}/setup-card', [MachineLibraryController::class, 'setup'])->whereUuid('instrument')->middleware('permission:instruments.view')->name('setup-card');
        Route::post('{instrument}/test-connection', [MachineLibraryController::class, 'testConnection'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('test-connection');
        Route::post('{instrument}/simulate', [MachineLibraryController::class, 'simulate'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('simulate');
        Route::get('{instrument}/map-suggestions', [MachineLibraryController::class, 'suggestions'])->whereUuid('instrument')->middleware('permission:instruments.view')->name('map-suggestions');
        Route::post('{instrument}/map-suggestions', [MachineLibraryController::class, 'acceptSuggestions'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('map-suggestions.accept');
        Route::get('parameter-search', [InstrumentController::class, 'parameterSearch'])->middleware('permission:instruments.view')->name('parameter-search');
        Route::get('messages', [InstrumentController::class, 'messages'])->middleware('permission:analyzer.view')->name('messages');
        Route::get('department-modes', [InstrumentController::class, 'departmentModes'])->middleware('permission:instruments.view')->name('department-modes');
        Route::put('department-modes/{department}', [InstrumentController::class, 'updateDepartmentMode'])->whereUuid('department')->middleware('permission:instruments.manage')->name('department-modes.update');
        Route::get('print-defaults', [InstrumentController::class, 'printDefaults'])->middleware('permission:instruments.view')->name('print-defaults');
        Route::put('print-defaults/{test}', [InstrumentController::class, 'setPrintDefault'])->whereUuid('test')->middleware('permission:instruments.manage')->name('print-defaults.update');
        Route::get('profiles', [InstrumentController::class, 'profiles'])->middleware('permission:instruments.view')->name('profiles');
        Route::post('profiles', [InstrumentController::class, 'storeProfile'])->middleware('permission:instruments.manage')->name('profiles.store');
        Route::get('profiles/{profile}', [InstrumentController::class, 'profile'])->whereUuid('profile')->middleware('permission:instruments.view')->name('profiles.show');
        Route::patch('profiles/{profile}', [InstrumentController::class, 'updateProfile'])->whereUuid('profile')->middleware('permission:instruments.manage')->name('profiles.update');
        Route::delete('profiles/{profile}', [InstrumentController::class, 'destroyProfile'])->whereUuid('profile')->middleware('permission:instruments.manage')->name('profiles.destroy');
        Route::post('profiles/{profile}/maps', [InstrumentController::class, 'storeProfileMap'])->whereUuid('profile')->middleware('permission:instruments.manage')->name('profiles.maps.store');
        Route::patch('profile-maps/{map}', [InstrumentController::class, 'updateProfileMap'])->whereUuid('map')->middleware('permission:instruments.manage')->name('profiles.maps.update');
        Route::delete('profile-maps/{map}', [InstrumentController::class, 'destroyProfileMap'])->whereUuid('map')->middleware('permission:instruments.manage')->name('profiles.maps.destroy');
        Route::post('{instrument}/apply-profile', [InstrumentController::class, 'applyProfile'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('apply-profile');
        Route::get('{instrument}', [InstrumentController::class, 'show'])->whereUuid('instrument')->middleware('permission:instruments.view')->name('show');
        Route::patch('{instrument}', [InstrumentController::class, 'update'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('update');
        Route::delete('{instrument}', [InstrumentController::class, 'destroy'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('destroy');
        Route::post('{instrument}/rotate-key', [InstrumentController::class, 'rotateKey'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('rotate-key');
        Route::delete('{instrument}/key', [InstrumentController::class, 'revokeKey'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('revoke-key');
        Route::post('{instrument}/maps', [InstrumentController::class, 'storeMap'])->whereUuid('instrument')->middleware('permission:instruments.manage')->name('maps.store');
        Route::patch('maps/{map}', [InstrumentController::class, 'updateMap'])->whereUuid('map')->middleware('permission:instruments.manage')->name('maps.update');
        Route::delete('maps/{map}', [InstrumentController::class, 'destroyMap'])->whereUuid('map')->middleware('permission:instruments.manage')->name('maps.destroy');
        Route::get('{instrument}/maintenance', [InstrumentController::class, 'maintenance'])->whereUuid('instrument')->middleware('permission:instruments.view')->name('maintenance');
        Route::post('{instrument}/maintenance', [InstrumentController::class, 'storeMaintenance'])->whereUuid('instrument')->middleware('permission:instruments.maintain')->name('maintenance.store');
    });

    // ---- inventory & purchasing -----------------------------------------------------------------------------------------------
    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::get('stock', [InventoryController::class, 'stock'])->middleware('permission:stock.view')->name('stock');
        Route::get('alerts', [InventoryController::class, 'alerts'])->middleware('permission:stock.view')->name('alerts');
        Route::get('batches', [InventoryController::class, 'batches'])->middleware('permission:stock.view')->name('batches');
        Route::get('movements', [InventoryController::class, 'movements'])->middleware('permission:stock.view')->name('movements');
        Route::post('opening', [InventoryController::class, 'opening'])->middleware('permission:stock.adjust')->name('opening');
        Route::post('batches/{batch}/adjust', [InventoryController::class, 'adjust'])->whereUuid('batch')->middleware('permission:stock.issue')->name('adjust');
        Route::post('batches/{batch}/quarantine', [InventoryController::class, 'quarantine'])->whereUuid('batch')->middleware('permission:stock.adjust')->name('quarantine');

        Route::get('purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('permission:purchase_orders.view')->name('po.index');
        Route::post('purchase-orders', [PurchaseOrderController::class, 'store'])->middleware('permission:purchase_orders.create')->name('po.store');
        Route::get('purchase-orders/{po}', [PurchaseOrderController::class, 'show'])->whereUuid('po')->middleware('permission:purchase_orders.view')->name('po.show');
        Route::patch('purchase-orders/{po}', [PurchaseOrderController::class, 'update'])->whereUuid('po')->middleware('permission:purchase_orders.create')->name('po.update');
        Route::post('purchase-orders/{po}/send', [PurchaseOrderController::class, 'send'])->whereUuid('po')->middleware('permission:purchase_orders.approve')->name('po.send');
        Route::post('purchase-orders/{po}/cancel', [PurchaseOrderController::class, 'cancel'])->whereUuid('po')->middleware('permission:purchase_orders.approve')->name('po.cancel');
        Route::post('purchase-orders/{po}/receive', [PurchaseOrderController::class, 'receive'])->whereUuid('po')->middleware('permission:purchase_orders.receive')->name('po.receive');
    });

    // ---- quality control ------------------------------------------------------------------------------------------------------
    Route::prefix('qc')->name('qc.')->group(function () {
        Route::get('summary', [QcController::class, 'summary'])->middleware('permission:qc.view')->name('summary');
        Route::get('runs', [QcController::class, 'runs'])->middleware('permission:qc.view')->name('runs.index');
        Route::post('runs', [QcController::class, 'storeRun'])->middleware('permission:qc.run')->name('runs.store');
        Route::get('runs/{run}', [QcController::class, 'showRun'])->whereUuid('run')->middleware('permission:qc.view')->name('runs.show');
        Route::post('runs/{run}/review', [QcController::class, 'review'])->whereUuid('run')->middleware('permission:qc.approve')->name('runs.review');
        Route::get('chart', [QcController::class, 'chart'])->middleware('permission:qc.view')->name('chart');
        Route::get('materials/{material}/targets', [QcController::class, 'targets'])->whereUuid('material')->middleware('permission:qc.view')->name('targets');
        Route::put('materials/{material}/targets', [QcController::class, 'saveTarget'])->whereUuid('material')->middleware('permission:qc.approve')->name('targets.save');
        Route::delete('targets/{target}', [QcController::class, 'destroyTarget'])->whereUuid('target')->middleware('permission:qc.approve')->name('targets.destroy');
    });
});
