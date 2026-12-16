<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DriverAttendanceController;
use App\Http\Controllers\Api\VehicleAttendanceController;
use App\Http\Middleware\CheckPermission;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| FMS mobile app API
|--------------------------------------------------------------------------
|
| Every URL here starts with /api/v1. The app signs in with the same email
| and password as the portal and then sends "Authorization: Bearer <token>".
| Each module needs the same role permission it needs on the portal.
|
*/

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('api.auth.login');

    Route::middleware('auth.mobile')->group(function () {
        Route::get('auth/me', [AuthController::class, 'me'])->name('api.auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');

        Route::prefix('driver-attendances')
            ->middleware(CheckPermission::class . ':driver_attendances')
            ->controller(DriverAttendanceController::class)
            ->name('api.driverAttendances.')
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('form-data', 'formData')->name('formData');
                Route::post('/', 'store')->name('store');
                Route::get('monthly', 'monthlyIndex')->name('monthly.index');
                Route::get('monthly/{driverId}', 'monthlyShow')->whereNumber('driverId')->name('monthly.show');
                Route::get('{id}', 'show')->whereNumber('id')->name('show');
                Route::put('{id}', 'update')->whereNumber('id')->name('update');
                Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
            });

        Route::prefix('vehicle-attendances')
            ->middleware(CheckPermission::class . ':vehicle_attendances')
            ->controller(VehicleAttendanceController::class)
            ->name('api.vehicleAttendances.')
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('form-data', 'formData')->name('formData');
                Route::post('/', 'store')->name('store');
                Route::get('monthly', 'monthlyIndex')->name('monthly.index');
                Route::get('monthly/{vehicleId}', 'monthlyShow')->whereNumber('vehicleId')->name('monthly.show');
                Route::get('{id}', 'show')->whereNumber('id')->name('show');
                Route::put('{id}', 'update')->whereNumber('id')->name('update');
                Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
            });
    });
});
