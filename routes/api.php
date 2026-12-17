<?php

use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\PinController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\EntitlementController;
use App\Http\Controllers\GatewayWebhookController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\SubscriptionController;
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
