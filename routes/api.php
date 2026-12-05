<?php

use App\Http\Controllers\Api\Customer\AuthController as CustomerAuthController;
use App\Http\Controllers\Api\Customer\BookingController as CustomerBookingController;
use App\Http\Controllers\Api\Customer\ProfileController as CustomerProfileController;
use App\Http\Controllers\Api\Customer\HomeController as CustomerHomeController;
use App\Http\Controllers\Api\Partner\AuthController;
use App\Http\Controllers\Api\Partner\CategoryController;
use App\Http\Controllers\Api\Partner\ClientController;
use App\Http\Controllers\Api\Partner\SalonOtpController;
use App\Http\Controllers\Api\Partner\SalonSetupController;
use App\Http\Controllers\Api\Partner\ServiceController;
use App\Http\Controllers\Api\Partner\StaffController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Partner\ManagerController;
use App\Http\Controllers\Api\Partner\BookingController;
use App\Http\Controllers\Api\Partner\ChangePasswordController;
use App\Http\Controllers\Api\Partner\OfferController;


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
                        Route::post('change-password/send-otp', [ChangePasswordController::class, 'sendOtp'])->middleware('throttle:3,1,partner-cpw-send');
                Route::post('change-password/verify-otp', [ChangePasswordController::class, 'verifyOtp'])->middleware('throttle:5,1,partner-cpw-verify');
                Route::post('change-password', [ChangePasswordController::class, 'change'])->middleware('throttle:5,1,partner-cpw');

        // Salon setup (replaced in Step 3)
        Route::get('salon-setup/info', [SalonSetupController::class, 'info']);
        Route::post('salon-setup', [SalonSetupController::class, 'store']);
        Route::post('salon/send-otp', [SalonOtpController::class, 'send']);
        Route::post('salon/verify-otp', [SalonOtpController::class, 'verify']);
        Route::middleware('abilities:owner')->group(function () {
            Route::get('managers', [ManagerController::class, 'index']);
            Route::post('managers/check-availability', [ManagerController::class, 'checkAvailability']);
            Route::post('managers', [ManagerController::class, 'store']);
            Route::get('managers/{id}', [ManagerController::class, 'show']);
            Route::post('managers/{id}/basic', [ManagerController::class, 'updateBasic']);
            Route::post('managers/{id}/credentials', [ManagerController::class, 'updateCredentials']);
            Route::post('managers/{id}/deactivate', [ManagerController::class, 'deactivate']);
            Route::post('managers/{id}/reactivate', [ManagerController::class, 'reactivate']);
            Route::delete('managers/{id}', [ManagerController::class, 'destroy']);
        });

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
            Route::get('bookings/create-check', [BookingController::class, 'createCheck']);
                Route::get('bookings/clients', [BookingController::class, 'clients']);
                Route::get('bookings/services', [BookingController::class, 'services']);
                // Route::get('bookings/slots', [BookingController::class, 'slots']);
                Route::get('bookings/staff-options', [BookingController::class, 'staffOptions']);
                Route::post('bookings/preview', [BookingController::class, 'preview']);
                Route::get('bookings', [BookingController::class, 'index']);
                Route::post('bookings', [BookingController::class, 'store']);
                Route::get('bookings/{booking}', [BookingController::class, 'show'])->whereNumber('booking');
                Route::post('bookings/{booking}/accept', [BookingController::class, 'accept'])->whereNumber('booking');
                Route::post('bookings/{booking}/complete', [BookingController::class, 'complete'])->whereNumber('booking');
                Route::post('bookings/{booking}/cancel', [BookingController::class, 'cancel'])->whereNumber('booking');
                Route::post('bookings/{booking}/ratings', [BookingController::class, 'rate'])->whereNumber('booking');
                Route::delete('bookings/{booking}', [BookingController::class, 'destroy'])->whereNumber('booking');
                Route::get('bookings/{booking}/available-services', [BookingController::class, 'availableServices'])->whereNumber('booking');
                Route::post('bookings/{booking}/services', [BookingController::class, 'addServices'])->whereNumber('booking');
                Route::delete('bookings/{booking}/items/{item}', [BookingController::class, 'removeItem'])->whereNumber(['booking', 'item']);
                Route::get('bookings/{booking}/items/{item}/staff-options', [BookingController::class, 'itemStaffOptions'])->whereNumber(['booking', 'item']);
                Route::post('bookings/{booking}/items/{item}/staff', [BookingController::class, 'changeStaff'])->whereNumber(['booking', 'item']);
                Route::post('bookings/{booking}/discount', [BookingController::class, 'setDiscount'])->whereNumber('booking');
                Route::delete('bookings/{booking}/discount', [BookingController::class, 'removeDiscount'])->whereNumber('booking');


            Route::get('offers/options', [OfferController::class, 'options']);
            Route::get('offers', [OfferController::class, 'index']);
            Route::post('offers', [OfferController::class, 'store']);
            Route::get('offers/{offer}', [OfferController::class, 'show'])->whereNumber('offer');
            Route::post('offers/{offer}', [OfferController::class, 'update'])->whereNumber('offer');
            Route::patch('offers/{offer}/status', [OfferController::class, 'status'])->whereNumber('offer');
            Route::delete('offers/{offer}', [OfferController::class, 'destroy'])->whereNumber('offer');     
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
        Route::get('profile', [CustomerProfileController::class, 'show']);
        Route::patch('profile', [CustomerProfileController::class, 'update']);
        Route::get('profile/looking-for', [CustomerProfileController::class, 'lookingFor']);
        Route::put('profile/looking-for', [CustomerProfileController::class, 'updateLookingFor']);
        Route::post('profile/photo', [CustomerProfileController::class, 'photo']);
        Route::post('profile/email/request-otp', [CustomerProfileController::class, 'requestEmailOtp'])->middleware('throttle:3,1,customer-profile-email-otp');
        Route::post('profile/email/verify-otp', [CustomerProfileController::class, 'verifyEmailOtp'])->middleware('throttle:5,1,customer-profile-email-verify');
        Route::post('profile/mobile/request-otp', [CustomerProfileController::class, 'requestMobileOtp'])->middleware('throttle:3,1,customer-profile-mobile-otp');
        Route::post('profile/mobile/verify-otp', [CustomerProfileController::class, 'verifyMobileOtp'])->middleware('throttle:5,1,customer-profile-mobile-verify');

        Route::get('report-reasons', [CustomerBookingController::class, 'reportReasons']);
        Route::get('home', [CustomerHomeController::class, 'index']);
        Route::get('search', [CustomerBookingController::class, 'search']);
        Route::get('salons', [CustomerBookingController::class, 'salons']);
        Route::get('salons/{salon}', [CustomerBookingController::class, 'showSalon'])->whereNumber('salon');
        Route::get('salons/{salon}/reviews', [CustomerHomeController::class, 'reviews'])->whereNumber('salon');
        Route::post('salons/{salon}/reports', [CustomerBookingController::class, 'reportSalon'])
            ->whereNumber('salon')->middleware('throttle:5,1,customer-salon-report');
        Route::get('salons/{salon}/services', [CustomerBookingController::class, 'services'])->whereNumber('salon');
        Route::get('salons/{salon}/slots', [CustomerBookingController::class, 'slots'])->whereNumber('salon');
        Route::get('salons/{salon}/staff-options', [CustomerBookingController::class, 'staffOptions'])->whereNumber('salon');
        Route::post('salons/{salon}/bookings/preview', [CustomerBookingController::class, 'preview'])->whereNumber('salon');
        Route::post('salons/{salon}/bookings', [CustomerBookingController::class, 'store'])
            ->whereNumber('salon')->middleware('throttle:10,1,customer-booking-create');
        Route::get('bookings', [CustomerBookingController::class, 'index']);
        Route::get('bookings/{booking}', [CustomerBookingController::class, 'show'])->whereNumber('booking');
        Route::get('bookings/{booking}/rebook', [CustomerBookingController::class, 'rebook'])->whereNumber('booking');
        Route::post('bookings/{booking}/cancel', [CustomerBookingController::class, 'cancel'])->whereNumber('booking');
        Route::post('bookings/{booking}/ratings', [CustomerBookingController::class, 'rate'])->whereNumber('booking');
    });
});
