<?php

use App\Constants\RolesConstants;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DevicesController;
use App\Http\Controllers\OrdersController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UsersController;
use App\Http\Middleware\CheckUserModel;
use App\Http\Middleware\SetRequestModel;


//Auth::routes();
// (the bare `Request` here used to resolve to the facade, so this route always returned 500)
Route::middleware('auth:sanctum')->get('/user', function (\Illuminate\Http\Request $request) {
    // is_admin is for the UI only (show the admin panel); admin routes check the role themselves
    return $request->user()->toArray() + ['is_admin' => \App\Services\BusinessAccess::isAdmin($request->user())];
});

Route::group(['prefix' => 'users', 'middleware' => 'auth:sanctum'], function () {
    Route::get('info', [UsersController::class, 'info']);
    Route::get('notifications', [UsersController::class, 'notificationsList']);
    Route::get('unread-notifications', [UsersController::class, 'unreadNotificationsCount']);
    Route::get('registration-sources', [UsersController::class, 'registrationSources']);
});

Route::group(['prefix' => 'verify', 'middleware' => 'auth:sanctum'], function () {
    Route::post('send-otp', [UsersController::class, 'sendOTP']);
    Route::post('check-code', [UsersController::class, 'validateCode']);
});

Route::group(['prefix' => 'auth'], function () {
    Route::post('login', [LoginController::class, 'login']);
    Route::post('register', [RegisterController::class, 'register']);
    Route::post('send-code', [RegisterController::class, 'sendCode']);
    Route::post('validate-code', [RegisterController::class, 'validateCode']);
    Route::post('forgot-password', [RegisterController::class, 'forgotPassword']);
    Route::post('reset-password', [RegisterController::class, 'resetPassword']);
});

// TODO :: add admin ability if not the same logged in user
Route::group(['prefix' => 'users/{modelId}',
    'middleware' => ['auth:sanctum', 'throttle:1000,1', SetRequestModel::class
        , CheckUserModel::class
    ]], function () {
    Route::get('/', [UsersController::class, 'index']);
    Route::post('/', [UsersController::class, 'update']);
    Route::post('/delete', [UsersController::class, 'destroy']);
    Route::get('/items', [UsersController::class, 'userItems']);
    Route::get('/settings', [SettingsController::class, 'listSettings']);
    Route::post('/settings', [SettingsController::class, 'createSetting']);
    Route::post('settings/set', [SettingsController::class, 'setSetting']);
//        Route::post('/settings/{settingId}', [SettingsController::class, 'updateSetting']);
    Route::get('/settings/{settingId}/delete', [SettingsController::class, 'deleteSetting']);
    Route::group(['prefix' => 'devices'], function () {
        Route::post('/', [DevicesController::class, 'create']);
        Route::post('/{id}', [DevicesController::class, 'update']);
    });
    Route::group(['prefix' => 'orders'], function () {
        Route::get('/', [OrdersController::class, 'userOrders']);
    });

    Route::group(['prefix' => 'contacts'], function () {
        Route::get('/', [ContactController::class, 'index']);
        Route::get('/{id}', [ContactController::class, 'show']);
        Route::post('/set', [ContactController::class, 'setUserContact']);;
        Route::post('/{id}/delete', [ContactController::class, 'destroy']);
    });

});

Route::group(['middleware' => [
    'auth:api',
    'role:' . RolesConstants::ADMIN . '|' . RolesConstants::BUSINESS_OWNER]
], function () {
    Route::group(['prefix' => 'users',], function () {
        Route::get('/', [UsersController::class, 'index']);
        Route::post('/', [UsersController::class, 'create']);
    });
});
