<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `flags` table — the SSoT for The Scouting Log.
 *
 * One row per flag. Verdicts are FIELD UPDATES on this row — never a separate
 * verdict/audit table in Phase 1. Stats are computed live from this table.
 *
 * See docs/database/DB-DESIGN.md for the full rationale, index breakdown, and
 * timezone/date-handling policy (APP_TIMEZONE=America/New_York).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flags', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();

            $table->string('player_name', 120);

            $table->enum('sport', ['MLB', 'NBA', 'NFL']);

            // Team code: 3–4 letter (HOU, NYY, ARI). Cap at 8 to allow
            // international/future codes without another migration.
            $table->string('team', 8);

            // Nullable — not every read is position-anchored.
            $table->string('position', 6)->nullable();

            // Matches the design's 200-char UI counter.
            $table->string('observation_note', 200);

            $table->enum('confidence_tier', ['high', 'medium', 'watch']);

            // CHECK constraint added below; UI only offers 1/2/3.
            $table->unsignedTinyInteger('conversion_window_days');

            // All *_date columns are in APP_TIMEZONE (America/New_York) — see DB-DESIGN.md §2.
            $table->date('flagged_date');

            // Stored, computed on insert as flagged_date + conversion_window_days.
            // Stored (not a MySQL GENERATED column) for portability and to allow indexing
            // without expression-index gymnastics.
            $table->date('window_closes_at');

            // NULL = active/pending. Field-updated when the window closes or the owner rules.
            $table->enum('verdict', ['hit', 'miss', 'expired'])->nullable();

            // NULL iff verdict IS NULL — enforced by CHECK below.
            $table->date('verdict_date')->nullable();

            $table->timestamps();

            // ---- Indexes ----
            // Primary dashboard index: Today's Attention + In Window lists, ordered by urgency.
            $table->index(
                ['user_id', 'verdict', 'window_closes_at'],
                'flags_user_verdict_close_idx'
            );

            // Filter/group-by sport (dashboard filter, hit-rate by sport).
            $table->index(
                ['user_id', 'verdict', 'sport'],
                'flags_user_verdict_sport_idx'
            );

            // Filter/group-by confidence tier; powers "Today's Top Plays" (high, active).
            $table->index(
                ['user_id', 'verdict', 'confidence_tier'],
                'flags_user_verdict_confidence_idx'
            );

            // Hit-rate broken down by conversion window (1/2/3 days).
            $table->index(
                ['user_id', 'verdict', 'conversion_window_days'],
                'flags_user_verdict_window_idx'
            );

            // Chronological listings and trend queries keyed on flagged_date.
            $table->index(
                ['user_id', 'flagged_date'],
                'flags_user_flagged_date_idx'
            );

            // Streak query & rolling hit-rate sparkline (order by verdict_date DESC
            // where verdict resolved).
            $table->index(
                ['user_id', 'verdict_date'],
                'flags_user_verdict_date_idx'
            );

            // Global (not user-scoped) index for the nightly expiry sweep.
            // Small cost now; correct behaviour when Phase 2 opens flag authorship.
            $table->index(
                ['verdict', 'window_closes_at'],
                'flags_verdict_close_sweep_idx'
            );
        });

        // ---- CHECK constraints (MySQL 8.0.16+) ----
        // Enforced natively by MySQL 8; application-layer validation still runs as
        // defense-in-depth. SQLite is used for local dev (Herd default) — SQLite
        // does NOT support ALTER TABLE ADD CONSTRAINT, so we skip the DDL there
        // and rely on the FlagService validation layer + the enum CHECK Laravel
        // adds inline on column create.
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE flags
                    ADD CONSTRAINT flags_window_days_valid_chk
                        CHECK (conversion_window_days IN (1, 2, 3)),
                    ADD CONSTRAINT flags_verdict_date_pairing_chk
                        CHECK (verdict IS NULL OR verdict_date IS NOT NULL),
                    ADD CONSTRAINT flags_verdict_date_ordering_chk
                        CHECK (verdict_date IS NULL OR verdict_date >= flagged_date)
            ");
        }
    }

    public function down(): void
    {
        // MySQL drops the CHECK constraints automatically with the table, but we drop
        // them explicitly to keep the down() readable and to succeed cleanly even if a
        // future migration decouples them.
        if (Schema::hasTable('flags') && DB::connection()->getDriverName() === 'mysql') {
            try {
                DB::statement("ALTER TABLE flags DROP CONSTRAINT flags_window_days_valid_chk");
                DB::statement("ALTER TABLE flags DROP CONSTRAINT flags_verdict_date_pairing_chk");
                DB::statement("ALTER TABLE flags DROP CONSTRAINT flags_verdict_date_ordering_chk");
            } catch (\Throwable $e) {
                // Fresh DBs may not have the constraints; the DROP TABLE below is authoritative.
            }
        }

        Schema::dropIfExists('flags');
    }
};
