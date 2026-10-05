<?php

use Illuminate\Support\Facades\Route;

// ============================================================
// Legal + content pages. Public, no auth, no middleware.
// Kept out of routes/web.php so this surface can be edited by
// the business-ops side without touching the Livewire routing
// table. Loaded by a `require` at the end of routes/web.php.
// ============================================================

Route::view('/terms', 'legal.terms')->name('legal.terms');
Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
Route::view('/responsible-gambling', 'responsible-gambling')->name('responsible-gambling');
Route::view('/contact', 'contact')->name('contact');
