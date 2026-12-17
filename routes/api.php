<?php

use App\Http\Controllers\AlertController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\PinController;
use App\Http\Controllers\CashDayController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\EntitlementController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExpenseParseController;
use App\Http\Controllers\GatewayWebhookController;
use App\Http\Controllers\LoyaltyRuleController;
use App\Http\Controllers\Menu;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SyncPullController;
use App\Http\Controllers\SyncPushController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', fn () => response()->json(['ok' => true]));

Route::prefix('v1')->group(function () {
    Route::post('auth/otp', [OtpController::class, 'send'])->middleware('throttle:otp');
    Route::post('auth/verify', [OtpController::class, 'verify'])->middleware('throttle:otp-verify');

    Route::post('webhooks/gateway', GatewayWebhookController::class);

    Route::middleware(['auth:sanctum', 'tenant', 'throttle:api'])->group(function () {
        Route::get('entitlements', [EntitlementController::class, 'show']);
        Route::get('subscription', [SubscriptionController::class, 'show']);
        Route::get('plans', [PlanController::class, 'index']);
        Route::get('sync/pull', SyncPullController::class)->middleware('throttle:sync');
        Route::post('sync/push', SyncPushController::class)->middleware('throttle:sync');

        // Menu: device or staff can read; owner/manager can change.
        $menu = [
            'categories' => Menu\CategoryController::class,
            'items' => Menu\ItemController::class,
            'variants' => Menu\ItemVariantController::class,
            'addon-groups' => Menu\AddonGroupController::class,
            'addons' => Menu\AddonController::class,
            'combos' => Menu\ComboController::class,
            'tax-rates' => Menu\TaxRateController::class,
            'tables' => Menu\DiningTableController::class,
        ];
        Route::prefix('menu')->group(function () use ($menu) {
            foreach ($menu as $path => $controller) {
                Route::get($path, [$controller, 'index']);
                Route::get("{$path}/{id}", [$controller, 'show'])->whereNumber('id');
            }

            Route::middleware(['abilities:user', 'role:owner,manager'])->group(function () use ($menu) {
                foreach ($menu as $path => $controller) {
                    Route::post($path, [$controller, 'store']);
                    Route::patch("{$path}/{id}", [$controller, 'update'])->whereNumber('id');
                    Route::delete("{$path}/{id}", [$controller, 'destroy'])->whereNumber('id');
                }
                Route::post('scans', [Menu\MenuScanController::class, 'store']);
                Route::get('scans/{id}', [Menu\MenuScanController::class, 'show'])->whereNumber('id');
                Route::post('scans/{id}/confirm', [Menu\MenuScanController::class, 'confirm'])->whereNumber('id');
            });

            // Cashiers mark items out of stock from the billing screen.
            Route::patch('items/{id}/availability', [Menu\ItemController::class, 'availability'])
                ->middleware(['abilities:user', 'role:owner,manager,cashier'])->whereNumber('id');
        });
        Route::post('auth/logout', [PinController::class, 'logout']);

        // Device token only (the phone, before a staff member signs in)
        Route::middleware('abilities:device')->group(function () {
            Route::get('devices/staff', [PinController::class, 'roster']);
            Route::post('auth/pin', [PinController::class, 'login']);
        });

        // Signed-in people
        Route::middleware('abilities:user')->group(function () {
            Route::post('devices/register', [DeviceController::class, 'register'])->middleware('role:owner,manager');
            Route::get('devices', [DeviceController::class, 'index'])->middleware('role:owner,manager');

            // Customers: cashiers can add and edit; owner/manager delete.
            Route::middleware('role:owner,manager,cashier')->group(function () {
                Route::get('customers', [CustomerController::class, 'index']);
                Route::get('customers/{id}', [CustomerController::class, 'show'])->whereNumber('id');
                Route::post('customers', [CustomerController::class, 'store']);
                Route::patch('customers/{id}', [CustomerController::class, 'update'])->whereNumber('id');
                Route::get('customers/{id}/ledger', [CustomerController::class, 'ledger'])->middleware('feature:monthly_tabs')->whereNumber('id');
                Route::post('customers/{id}/tab-payments', [CustomerController::class, 'tabPayment'])->middleware('feature:monthly_tabs')->whereNumber('id');
                Route::middleware('feature:loyalty')->group(function () {
                    Route::get('customers/{id}/loyalty', [CustomerController::class, 'loyalty'])->whereNumber('id');
                    Route::post('customers/{id}/loyalty/redeem', [CustomerController::class, 'redeem'])->whereNumber('id');
                });
                Route::get('cash-days/{date}', [CashDayController::class, 'show']);
                Route::post('cash-days/open', [CashDayController::class, 'open']);
                Route::post('cash-days/close', [CashDayController::class, 'close']);
                Route::apiResource('expenses', ExpenseController::class)->only(['index', 'show', 'store', 'update']);
                Route::post('expenses/parse', [ExpenseParseController::class, 'store']);
                Route::get('expenses/parse/{id}', [ExpenseParseController::class, 'show']);
            });

            Route::middleware('role:owner,manager')->group(function () {
                Route::middleware('feature:theft_alerts')->group(function () {
                    Route::get('alerts', [AlertController::class, 'index']);
                    Route::post('alerts/{id}/acknowledge', [AlertController::class, 'acknowledge'])->whereNumber('id');
                    Route::get('alert-rules', [AlertController::class, 'rules']);
                    Route::put('alert-rules/{type}', [AlertController::class, 'updateRule']);
                });
                Route::delete('customers/{id}', [CustomerController::class, 'destroy'])->whereNumber('id');
                Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy']);
                Route::apiResource('loyalty-rules', LoyaltyRuleController::class)->parameters(['loyalty-rules' => 'id'])->middleware('feature:loyalty');

                Route::middleware('feature:supplier_dues')->group(function () {
                    Route::apiResource('suppliers', SupplierController::class)->parameters(['suppliers' => 'id']);
                    Route::get('suppliers/{id}/bills', [SupplierController::class, 'bills']);
                    Route::post('suppliers/{id}/bills', [SupplierController::class, 'storeBill']);
                    Route::post('suppliers/{id}/payments', [SupplierController::class, 'storePayment']);
                });

                Route::middleware('feature:stock')->group(function () {
                    Route::apiResource('ingredients', StockController::class)->parameters(['ingredients' => 'id']);
                    Route::get('stock', [StockController::class, 'levels']);
                    Route::post('stock/movements', [StockController::class, 'move']);
                    Route::get('menu/items/{id}/recipe', [StockController::class, 'recipe']);
                    Route::put('menu/items/{id}/recipe', [StockController::class, 'setRecipe']);
                });
            });

            Route::middleware('role:owner')->group(function () {
                Route::post('cash-days/reopen', [CashDayController::class, 'reopen']);
                Route::delete('devices/{device}', [DeviceController::class, 'revoke']);
                Route::post('subscription/trial', [SubscriptionController::class, 'trial']);
                Route::post('subscription/autopay', [SubscriptionController::class, 'autopay']);
                Route::post('subscription/cancel', [SubscriptionController::class, 'cancel']);
                Route::apiResource('staff', StaffController::class)->parameters(['staff' => 'staff']);
            });
        });
    });
});
