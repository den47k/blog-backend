<?php

use App\Http\Controllers\Auth\OAuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth/oauth')->group(function () {
    Route::middleware('throttle:auth-oauth')->group(function () {
        Route::get('{provider}/redirect', [OAuthController::class, 'redirect'])
            ->where('provider', 'google|github');
        Route::get('{provider}/callback', [OAuthController::class, 'callback'])
            ->where('provider', 'google|github');
    });

    Route::middleware(['auth:sanctum', 'abilities:oauth:link:pending', 'throttle:auth-password-confirm'])->group(function () {
        Route::post('{provider}/link/confirm', [OAuthController::class, 'confirmLink'])
            ->where('provider', 'google|github');
    });

    Route::middleware(['auth:sanctum', 'abilities:*'])->group(function () {
        Route::middleware('throttle:auth-oauth')->group(function () {
            Route::get('{provider}/link', [OAuthController::class, 'linkRedirect'])
                ->where('provider', 'google|github');
            Route::post('{provider}/link/callback', [OAuthController::class, 'linkCallback'])
                ->where('provider', 'google|github');
        });
        Route::get('identities', [OAuthController::class, 'identities']);
        Route::delete('identities/{id}', [OAuthController::class, 'unlink'])->whereUuid('id');
    });
});
