<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * watchlist_entries — the "star a pick on /today, come back to it later"
 * surface. Scoped to a single day: the nightly `watchlist:cleanup` command
 * deletes everything with watched_on < today so stale picks never pile up.
 *
 * Same lifecycle as the slate itself (TODAY-only) by design — the point
 * is a quick "set aside and decide later today," not a long-term shortlist.
 *
 * See app/Services/Watchlist/WatchlistService.php for the write path,
 * app/Livewire/WatchlistPage.php for the read page, and
 * app/Console/Commands/WatchlistCleanupCommand.php for the nightly sweep.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watchlist_entries', function (Blueprint $t) {
            $t->id();

            $t->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();

            // Sport code mirrors the slate's uppercase convention — MLB,
            // NFL, NHL, NBA. Not an enum so a future sport (CFB, UFC)
            // doesn't need a schema change.
            $t->string('sport', 8);

            $t->string('player_name', 120);

            // Nullable because an entry starred against a watchlist card
            // that was missing a team code (defensive-only) still saves.
            $t->string('team', 16)->nullable();
            $t->string('position', 8)->nullable();

            // Market the pick is for — "Anytime HR", "Anytime TD",
            // "Anytime Goal", "First Basket". Lets the watchlist page
            // render a market tag per row without re-reading the slate.
            $t->string('market', 32)->nullable();

            // Sport-native player id as a string so the four shapes
            // (mlb_id int, espn_id int, nhl_id int, nba_id int) can
            // all live in one column. Nullable because a slate row
            // without an id (initials-only fallback) can still star.
            $t->string('external_id', 32)->nullable();

            // Snapshot of score/tier/fair-odds/implied so the
            // /watchlist page renders without re-fetching the slate.
            // JSON on SQLite (dev) is TEXT; on MySQL (prod) is JSON.
            // Null-safe at read time — the view tolerates missing keys.
            $t->json('payload')->nullable();

            // Y-m-d in APP_TIMEZONE (America/New_York). Indexed with
            // user_id so the cleanup query hits a composite index and
            // the per-user "today's watchlist" read is one range scan.
            $t->date('watched_on');

            $t->timestamps();

            // ---- Indexes ----
            // Dedup — re-clicking the star for the same pick on the
            // same day is a toggle, not a duplicate row.
            $t->unique(
                ['user_id', 'sport', 'player_name', 'watched_on'],
                'watchlist_user_sport_player_day_uq'
            );

            // Powers the nightly cleanup query (watched_on < today).
            $t->index(['user_id', 'watched_on'], 'watchlist_user_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watchlist_entries');
    }
};
