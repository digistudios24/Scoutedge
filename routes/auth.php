<?php

use App\Http\Controllers\Auth\VerifyEmailController;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::middleware('guest')->group(function () {
    // BR-010 — /register is 404 whenever INVITE_CODE_REQUIRED=true.
    // Volt POSTs to the same URL; the middleware guards both verbs.
    Volt::route('register', 'pages.auth.register')
        ->middleware('register.open')
        ->name('register');

    Volt::route('login', 'pages.auth.login')
        ->name('login');

    Volt::route('forgot-password', 'pages.auth.forgot-password')
        ->name('password.request');

    Volt::route('reset-password/{token}', 'pages.auth.reset-password')
        ->name('password.reset');
});

Route::middleware('auth')->group(function () {
    Volt::route('verify-email', 'pages.auth.verify-email')
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Volt::route('confirm-password', 'pages.auth.confirm-password')
        ->name('password.confirm');

    // POST /logout — named endpoint used by non-Volt layouts
    // (layouts.subscriber, errors.subscription-inactive). Volt nav
    // still logs out via the Livewire action directly; this route is
    // additive and does not touch existing flows.
    Route::post('logout', function (\Illuminate\Http\Request $request) {
        (new \App\Livewire\Actions\Logout())();
        return redirect('/');
    })->name('logout');
});
