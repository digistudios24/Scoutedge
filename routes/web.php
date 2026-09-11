<?php

use App\Http\Controllers\HealthController;
use App\Livewire\ActiveFlags;
use App\Livewire\FlagLog;
use App\Livewire\Onboarding;
use App\Livewire\PersonalStats;
use App\Livewire\PickCard;
use Illuminate\Support\Facades\Route;

// ============================================================
// Public / guest routes
// ============================================================
Route::view('/', 'welcome')->name('home');

// ARCHITECTURE.md §5 — process-level health endpoint.
Route::get('/health', HealthController::class)->name('health');

// Design system showcase — dev/staging only. Never served in production.
Route::view('/design-system', 'design-system')
    ->name('design-system');

// ============================================================
// Owner-only routes (the personal scouting instrument)
// ============================================================
Route::middleware(['auth', 'owner'])->group(function () {

    // Phase 1 — Daily Flag Log (the 30-second logging form).
    Route::get('/flags/new', FlagLog::class)->name('flags.new');
    // Same component in edit mode — Flag is route-model-bound and
    // FlagLog::mount() enforces ownership + verdict-lock (BR-005).
    Route::get('/flags/{flag}/edit', FlagLog::class)->name('flags.edit');

    // Phase 2 — Active Flags dashboard (the command center).
    Route::get('/flags', ActiveFlags::class)->name('flags.index');
    Route::get('/dashboard', ActiveFlags::class)->name('dashboard'); // Redirect owner from generic dashboard.

    // Phase 3 — Personal Stats (the proof engine).
    Route::get('/stats', PersonalStats::class)->name('stats');
});

// ============================================================
// Subscriber routes (Whop-gated in Phase 4; manual in Phase 2).
// Subscribers see ONLY the Pick Card. Never owner surfaces.
// ============================================================
Route::middleware(['auth', 'subscriber.active'])->group(function () {

    // Phase 4 — Daily Pick Card.
    Route::get('/pick', PickCard::class)->name('pick.today');
});

// ============================================================
// Onboarding — any authed user, first visit
// ============================================================
Route::middleware('auth')->group(function () {
    Route::get('/onboarding', Onboarding::class)->name('onboarding');
});

// ============================================================
// Profile (Breeze default, kept)
// ============================================================
Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

require __DIR__.'/auth.php';
