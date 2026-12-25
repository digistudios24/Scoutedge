<?php

use App\Http\Controllers\HealthController;
use App\Livewire\ActiveFlags;
use App\Livewire\BacktestPage;
use App\Livewire\DecidedFlags;
use App\Livewire\EdgeBoard;
use App\Livewire\FlagLog;
use App\Livewire\MatchupsBoard;
use App\Livewire\Onboarding;
use App\Livewire\ParlayBuilder;
use App\Livewire\PersonalStats;
use App\Livewire\PickCard;
use App\Livewire\Today;
use App\Livewire\WatchlistPage;
use Illuminate\Support\Facades\Route;

// ============================================================
// Public / guest routes
// ============================================================
Route::view('/', 'welcome')->name('home');

// Public verified track record. Picks stay hidden until graded.
Route::get('/record', [\App\Http\Controllers\TrackRecordController::class, 'index'])->name('record');
Route::get('/record/{sport}/{date}.json', [\App\Http\Controllers\TrackRecordController::class, 'json'])
    ->where(['sport' => 'nhl|nfl', 'date' => '\d{4}-\d{2}-\d{2}'])
    ->name('record.json');

// ARCHITECTURE.md §5 — process-level health endpoint.
Route::get('/health', HealthController::class)->name('health');

// Cache / asset / deploy-state health. JSON. Behind owner middleware
// so it never leaks slate schema internals to the public, and so an
// uptime-check needs to authenticate OR the operator hits it signed-in.
Route::get('/health/cache', \App\Http\Controllers\CacheHealthController::class)
    ->middleware(['auth', 'owner'])
    ->name('health.cache');

// Design system showcase — dev/staging only. Never served in production.
Route::view('/design-system', 'design-system')
    ->name('design-system');

// ============================================================
// /dashboard — role-aware post-login landing. Breeze's auth views all
// redirect to route('dashboard') by default; we resolve THAT route to
// the correct surface for the user's role so subscribers never bounce
// into the owner 403 wall after signing in.
// ============================================================
Route::get('/dashboard', function () {
    $user = auth()->user();
    if ($user?->role === 'owner') {
        return redirect()->route('flags.index');
    }
    if ($user?->role === 'subscriber' && in_array($user->subscription_status, ['active', 'trialing'], true)) {
        return redirect()->route('pick.today');
    }
    return redirect()->route('home');
})->middleware('auth')->name('dashboard');

// ============================================================
// Owner-only routes (the personal scouting instrument)
// `verified` gates the whole surface — every new signup lands on
// /verify-email first and only reaches /flags etc. after clicking
// the signed link in their inbox. Matches the subscriber route group
// below so the paid and free paths both require a confirmed email.
// ============================================================
Route::middleware(['auth', 'verified', 'owner'])->group(function () {

    // Phase 1 — Daily Flag Log (the 30-second logging form).
    Route::get('/flags/new', FlagLog::class)->name('flags.new');

    // Decided-flag history (the review loop). MUST be registered BEFORE
    // /flags/{flag}/edit so the literal segment "history" is never
    // mistaken for a flag id if a future route ever accepts /flags/{flag}.
    Route::get('/flags/history', DecidedFlags::class)->name('flags.history');

    // Same component in edit mode — Flag is route-model-bound and
    // FlagLog::mount() enforces ownership + verdict-lock (BR-005).
    Route::get('/flags/{flag}/edit', FlagLog::class)->name('flags.edit');

    // Phase 2 — Active Flags dashboard (the command center).
    Route::get('/flags', ActiveFlags::class)->name('flags.index');

    // Phase 3 — Personal Stats (the proof engine).
    Route::get('/stats', PersonalStats::class)->name('stats');

    // Today's slate — daily discovery shortcut.
    Route::get('/today', Today::class)->name('today');

    // Yesterday's snapshot — the scoring log. Reads slate_snapshots
    // populated nightly by slate:snapshot and graded by slate:grade.
    Route::get('/yesterday', \App\Livewire\Yesterday::class)->name('yesterday');

    // Watchlist — today's starred picks across every sport. Nightly
    // `watchlist:cleanup` empties entries with watched_on < today so
    // this is a TODAY-only surface, same lifecycle as /today itself.
    Route::get('/watchlist', WatchlistPage::class)->name('watchlist.index');

    // Parlay builder — three-leg ticket assembly against today's slate
    // under one of four pre-set strategies.
    Route::get('/parlay-builder', ParlayBuilder::class)->name('parlay.builder');

    // Weekly NFL matchup difficulty board — EASY/NEUTRAL/TOUGH/BRUTAL per
    // position across every game in the next 7 days. View-only reuse of the
    // NflDefenseEpaService pool /today already warms.
    Route::get('/matchups', MatchupsBoard::class)->name('matchups.index');

    // Edge Board — rank every pick on today's slate across all four sports
    // by edge over the market (model probability − book implied probability).
    // Reuses the four TodaySlate* caches + LineShoppingService; no new HTTP.
    Route::get('/edges', EdgeBoard::class)->name('edges.index');

    // Backtest / Filter Calibration — "which combinations of model
    // attributes historically hit?". Reads slate_snapshots directly;
    // read-only, 5-minute cached per filter hash.
    Route::get('/backtest', BacktestPage::class)->name('backtest.index');
});

// ============================================================
// Subscriber routes (Whop-gated in Phase 4; manual in Phase 2).
// Subscribers see ONLY the Pick Card. Never owner surfaces.
// ============================================================
Route::middleware(['auth', 'verified', 'subscriber.active'])->group(function () {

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
// Email unsubscribe — one-click, no login.
// Token is Str::random(32), minted at user creation / first digest
// send; GET flips `email_opt_in` → false and renders a confirmation
// screen. Unknown token → 404 (never leak "which users exist").
// ============================================================
Route::get('/email/unsubscribe/{token}', function (string $token) {
    $user = \App\Models\User::query()
        ->where('email_unsubscribe_token', $token)
        ->first();

    abort_if($user === null, 404);

    $user->email_opt_in = false;
    $user->save();

    return response()->view('email-unsubscribed', [
        'email' => $user->email,
    ]);
})->name('email.unsubscribe');

require __DIR__.'/auth.php';
require __DIR__.'/legal.php';
