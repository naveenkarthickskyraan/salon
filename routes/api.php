<?php

use App\Http\Controllers\Api\Customer\AuthController as CustomerAuthController;
use App\Http\Controllers\Api\Partner\AuthController;
use App\Http\Controllers\Api\Partner\CategoryController;
use App\Http\Controllers\Api\Partner\ClientController;
use App\Http\Controllers\Api\Partner\SalonOtpController;
use App\Http\Controllers\Api\Partner\SalonSetupController;
use App\Http\Controllers\Api\Partner\ServiceController;
use App\Http\Controllers\Api\Partner\StaffController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Partner app
|--------------------------------------------------------------------------
*/
Route::prefix('partner')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('verify-otp', [AuthController::class, 'verifyOtp']);
    Route::post('resend-otp', [AuthController::class, 'resendOtp']);
    Route::post('login', [AuthController::class, 'login']);
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('forgot-password/verify', [AuthController::class, 'forgotVerify']);
    Route::post('reset-password', [AuthController::class, 'resetPassword']);

    // only a PARTNER token can open these (a customer token gets 403)
    Route::middleware(['auth:sanctum', 'user.type:partner'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);

        // Salon setup
        Route::post('salon-setup', [SalonSetupController::class, 'store']);
        Route::post('salon/send-otp', [SalonOtpController::class, 'send']);
        Route::post('salon/verify-otp', [SalonOtpController::class, 'verify']);

        // Everything below belongs to one salon (branch)
        Route::prefix('salons/{salon}')->whereNumber('salon')->group(function () {
            // Services and categories
            Route::get('service-options', [ServiceController::class, 'options']);
            Route::get('services', [ServiceController::class, 'index']);
            Route::post('services', [ServiceController::class, 'store']);
            Route::get('services/{service}', [ServiceController::class, 'show']);
            Route::post('services/{service}', [ServiceController::class, 'update']);
            Route::patch('services/{service}/visibility', [ServiceController::class, 'visibility']);
            Route::delete('services/{service}', [ServiceController::class, 'destroy']);
            Route::post('services/{service}/move', [ServiceController::class, 'move']);

            Route::get('categories', [CategoryController::class, 'index']);
            Route::delete('categories/{category}', [CategoryController::class, 'destroy']);

            // Staff
            Route::get('staff-roles', [StaffController::class, 'roles']);
            Route::get('staff', [StaffController::class, 'index']);
            Route::post('staff', [StaffController::class, 'store']);
            Route::get('staff/{staff}', [StaffController::class, 'show']);
            Route::post('staff/{staff}', [StaffController::class, 'update']);
            Route::patch('staff/{staff}/status', [StaffController::class, 'status']);
            Route::delete('staff/{staff}', [StaffController::class, 'destroy']);

            // Clients
            Route::get('clients', [ClientController::class, 'index']);
            Route::post('clients', [ClientController::class, 'store']);
            Route::get('clients/{client}', [ClientController::class, 'show']);
            Route::post('clients/{client}', [ClientController::class, 'update']);
            Route::patch('clients/{client}/status', [ClientController::class, 'status']);
        });
    });
});

/*
|--------------------------------------------------------------------------
| Customer app
|--------------------------------------------------------------------------
*/
Route::prefix('customer')->group(function () {
    Route::post('register', [CustomerAuthController::class, 'register'])->middleware('throttle:5,1,customer-register');
    Route::post('login', [CustomerAuthController::class, 'login'])->middleware('throttle:5,1,customer-login');
    Route::post('verify-otp', [CustomerAuthController::class, 'verifyOtp'])->middleware('throttle:5,1,customer-verify');
    Route::post('resend-otp', [CustomerAuthController::class, 'resendOtp'])->middleware('throttle:3,1,customer-resend');

    // only a CUSTOMER token can open these
    Route::middleware(['auth:sanctum', 'user.type:customer'])->group(function () {
        Route::post('logout', [CustomerAuthController::class, 'logout']);
    });
});