<?php

use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\PinController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\EntitlementController;
use App\Http\Controllers\GatewayWebhookController;
use App\Http\Controllers\Menu;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\SubscriptionController;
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

            Route::middleware('role:owner')->group(function () {
                Route::delete('devices/{device}', [DeviceController::class, 'revoke']);
                Route::post('subscription/trial', [SubscriptionController::class, 'trial']);
                Route::post('subscription/autopay', [SubscriptionController::class, 'autopay']);
                Route::post('subscription/cancel', [SubscriptionController::class, 'cancel']);
                Route::apiResource('staff', StaffController::class)->parameters(['staff' => 'staff']);
            });
        });
    });
});
