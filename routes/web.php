<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Http\Controllers\ActivityController;
use Iquesters\Foundation\Http\Controllers\BusinessEntityController;
use Iquesters\Foundation\Http\Controllers\ConfigController;
use Iquesters\Foundation\Http\Controllers\EntityController;
use Iquesters\Foundation\Http\Controllers\JobController;
use Iquesters\Foundation\Http\Controllers\MasterDataController;
use Iquesters\Foundation\Http\Controllers\ModuleController;
use Iquesters\Foundation\Http\Controllers\ModuleDashboardController;
use Iquesters\Foundation\Http\Controllers\NavigationController;
use Iquesters\Foundation\Http\Controllers\NavigationItemController;
use Iquesters\Foundation\Http\Controllers\QueueManagementController;
use Iquesters\Foundation\Support\LocalTime;

Route::middleware('web')->group(function () {
    // -----------------------------
    // Browser timezone POST route
    // -----------------------------
    Route::post('/timezone', function (Request $request) {
        // Only a real time zone (a bad value would break every page that shows a time).
        if (LocalTime::isZone($request->timezone)) {
            session(['timezone' => $request->timezone]);
        }

        return response()->noContent();
    })->name('timezone.store');

    // A module's dashboard: the fixed first item of its sidebar (users with access to the module).
    Route::middleware('auth')->get('/dashboard/{module}', [ModuleDashboardController::class, 'show'])
        ->where('module', '[A-Za-z0-9_-]+')->name('module.dashboard');

    // One entry of the activity log (the list is the report "activity" of the report module): a
    // super-admin, or an admin of the entry's organisation (the controller checks).
    Route::middleware('auth')->get('/activities/{uid}', [ActivityController::class, 'show'])->whereUuid('uid')->name('activities.show');
    // The History tab of a record: its entries, newest first, a page at a time (same people).
    Route::middleware('auth')->get('/activities/of/{type}/{uid}', [ActivityController::class, 'of'])->where(['type' => '[a-z][a-z0-9_]{0,63}', 'uid' => '[A-Za-z0-9-]{1,36}'])->name('activities.of');

    Route::middleware(['auth', 'ensure.admin'])->group(function () {
        Route::prefix('entity')->name('entities.')->group(function () {
            Route::get('/', [EntityController::class, 'index'])->name('index');
            Route::get('/create', [EntityController::class, 'create'])->name('create');
            Route::post('/', [EntityController::class, 'store'])->name('store');
            Route::get('/{entityUid}/edit', [EntityController::class, 'edit'])->name('edit');
            Route::post('/{entityUid}/generate-form-schema', [EntityController::class, 'generateFormSchemaFromEntity'])->name('generate-form-schema');
            Route::post('/{entityUid}/generate-table-schema', [EntityController::class, 'generateTableSchemaFromEntity'])->name('generate-table-schema');
            Route::put('/entities/{entityUid}', [EntityController::class, 'update'])->name('update');
            Route::delete('/{entityUid}', [EntityController::class, 'destroy'])->name('destroy');
            Route::post('/{entityUid}/publish', [EntityController::class, 'publish'])->name('publish');
            Route::get('/{entityUid}', [EntityController::class, 'show'])->name('show');
        });

        // Business entities: one record over several entity tables (records via the user-interface API).
        Route::prefix('business-entity')->name('business-entities.')->group(function () {
            Route::get('/', [BusinessEntityController::class, 'index'])->name('index');
            Route::get('/create', [BusinessEntityController::class, 'create'])->name('create');
            Route::post('/', [BusinessEntityController::class, 'store'])->name('store');
            // Builder helpers: validate without saving (review step), and a table's columns.
            Route::post('/check', [BusinessEntityController::class, 'check'])->name('check');
            Route::get('/columns', [BusinessEntityController::class, 'columns'])->name('columns');
            Route::get('/{uid}/edit', [BusinessEntityController::class, 'edit'])->name('edit');
            Route::put('/{uid}', [BusinessEntityController::class, 'update'])->name('update');
            Route::delete('/{uid}', [BusinessEntityController::class, 'destroy'])->name('destroy');
        });

        // Module-Role assignment routes
        Route::get('/modules/assign-to-role', [ModuleController::class, 'assignToRole'])->name('modules.assign-to-role');
        Route::put('/modules/{role}/assign', [ModuleController::class, 'updateRoleModules'])->name('modules.update-role-modules');
        Route::get('/modules/role/{role}', [ModuleController::class, 'getRoleModules'])->name('modules.role-modules');

        Route::prefix('modules/config')->group(function () {
            Route::get('/', [ConfigController::class, 'index'])->name('modules.config.index');
            Route::get('/{module?}', [ConfigController::class, 'index'])->name('modules.config.show');
            Route::put('/{module}', [ConfigController::class, 'update'])->name('modules.config.update');
        });

        Route::resource('master-data', MasterDataController::class)->parameters([
            'master-data' => 'master_datum',
        ]);

        // Navigation editor: sidebar items and their tabs (navigation_items).
        Route::prefix('navigation-items')->name('navigation-items.')->group(function () {
            Route::get('/', [NavigationItemController::class, 'index'])->name('index');
            Route::get('/create', [NavigationItemController::class, 'create'])->name('create');
            Route::post('/', [NavigationItemController::class, 'store'])->name('store');
            Route::post('/reorder', [NavigationItemController::class, 'reorder'])->name('reorder');
            Route::get('/{uid}/edit', [NavigationItemController::class, 'edit'])->name('edit');
            Route::put('/{uid}', [NavigationItemController::class, 'update'])->name('update');
            Route::delete('/{uid}', [NavigationItemController::class, 'destroy'])->name('destroy');
            Route::post('/{uid}/restore', [NavigationItemController::class, 'restore'])->name('restore');
        });

        Route::prefix('navigations')->group(function () {
            Route::get('/', [NavigationController::class, 'index'])->name('navigations.index');
            Route::get('/details', [NavigationController::class, 'details'])->name('navigation.details');
            Route::get('/module/{moduleUid}/sub-menu', [NavigationController::class, 'loadModuleSubMenu'])->name('navigation.module.submenu');
            Route::post('/save-order', [NavigationController::class, 'saveOrder'])->name('navigation.save-order');
            Route::post('/save-submenu-order', [NavigationController::class, 'saveSubmenuOrder'])->name('navigation.save-submenu-order');
        });

        Route::prefix('jobs')->group(function () {
            Route::get('/', [JobController::class, 'index'])->name('jobs.index');
            Route::get('/completed', [JobController::class, 'completed'])->name('jobs.completed');
            Route::get('/failed', [JobController::class, 'failed'])->name('jobs.failed');
        });

        Route::get('/queue-management', [QueueManagementController::class, 'index'])->name('smart-messenger.queue-management');
    });

    Route::prefix('api/smart-messenger/queue-management')->middleware(['auth', 'ensure.admin'])->group(function () {

        Route::get('/scheduler/status',
            [QueueManagementController::class, 'getSchedulerStatus']
        );

        Route::post('/scheduler/start',
            [QueueManagementController::class, 'startScheduler']
        );

        Route::post('/scheduler/stop',
            [QueueManagementController::class, 'stopScheduler']
        );

        Route::get('/queues',
            [QueueManagementController::class, 'getQueues']
        );

        Route::get('/queues/{queueName}/details',
            [QueueManagementController::class, 'getQueueDetails']
        );

        Route::post('/queues/{queueName}/start-workers',
            [QueueManagementController::class, 'startWorkers']
        );

        Route::post('/failed-jobs/{jobId}/retry',
            [QueueManagementController::class, 'retryFailedJob']
        );

        Route::delete('/failed-jobs/{jobId}',
            [QueueManagementController::class, 'deleteFailedJob']
        );
    });

});

require __DIR__.'/api.php';
