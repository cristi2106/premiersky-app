<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\WebAuthn\PasskeyController;
use App\Http\Controllers\WebAuthn\WebAuthnLoginController;
use Illuminate\Support\Facades\Route;

// Submitting the login form must always be judged on the credentials it
// carries. Under 'guest' the framework redirects an already-authenticated
// request straight to the dashboard without reaching the controller, so a
// stale session in the browser makes *any* password -- including a wrong one
// -- look like a successful login. Keep GET behind 'guest' (sending a signed-in
// user to their dashboard is fine), but let POST reach Auth::attempt() every
// time so a bad password always fails visibly.
// (LoginRequest::ensureIsNotRateLimited() already throttles per email+IP.)
Route::post('login', [AuthenticatedSessionController::class, 'store']);

// "Sign in with Face ID" (passkeys). Like POST /login these stay outside
// 'guest' so a ceremony is always judged on its own signature. Throttled per
// IP: 10 requests/minute is plenty for a human and stops scripted hammering.
Route::middleware('throttle:10,1')->group(function () {
    Route::post('webauthn/login/options', [WebAuthnLoginController::class, 'options'])
        ->name('webauthn.login.options');
    Route::post('webauthn/login', [WebAuthnLoginController::class, 'login'])
        ->name('webauthn.login');
});

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::middleware('auth')->group(function () {
    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    // Profile > "Face ID & passkeys"
    Route::post('profile/passkeys/confirm-password', [PasskeyController::class, 'confirmPassword'])
        ->middleware('throttle:6,1')
        ->name('passkeys.confirm-password');

    Route::middleware(['password.confirm', 'throttle:10,1'])->group(function () {
        Route::post('profile/passkeys/options', [PasskeyController::class, 'options'])
            ->name('passkeys.options');
        Route::post('profile/passkeys', [PasskeyController::class, 'store'])
            ->name('passkeys.store');
    });

    Route::delete('profile/passkeys', [PasskeyController::class, 'destroy'])
        ->name('passkeys.destroy');
});
