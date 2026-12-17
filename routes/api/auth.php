<?php

use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\SessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:auth-burst')->group(function () {
    Route::post('/auth/login', [SessionController::class, 'login']);
    Route::post('/auth/register/start', [RegisterController::class, 'start']);
    Route::post('/auth/password/forgot', [PasswordController::class, 'forgot'])->name('password.email');
    Route::post('/auth/password/reset', [PasswordController::class, 'reset'])->name('password.update');
});

Route::middleware(['auth:sanctum', 'abilities:register:pending'])->group(function () {
    Route::middleware('throttle:auth-otp')->group(function () {
        Route::post('/auth/register/verify-email', [RegisterController::class, 'verifyEmail']);
        Route::post('/auth/register/resend-otp', [RegisterController::class, 'resendOtp']);
    });
    Route::post('/auth/register/profile', [RegisterController::class, 'completeProfile']);
    Route::get('/auth/register/suggest-tag', [RegisterController::class, 'suggestTag']);
});

Route::middleware(['auth:sanctum', 'abilities:*'])->group(function () {
    Route::post('/auth/logout', [SessionController::class, 'logout']);
    Route::post('/auth/logout/all', [SessionController::class, 'logoutAll']);
    Route::get('/auth/me', [SessionController::class, 'me']);
    Route::put('/auth/password', [PasswordController::class, 'change'])->middleware('throttle:auth-password-confirm');
    Route::post('/auth/password/set/code', [PasswordController::class, 'sendSetCode'])->middleware('throttle:auth-otp');
    Route::post('/auth/password/set', [PasswordController::class, 'set'])->middleware('throttle:auth-password-confirm');
});
