<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature expansion (2026-09-11) — sport-specific data, odds tracking,
 * factor-based confidence tiers. See SSOT.md §4 amendments:
 *   BR-004 — conversion window is now {1, 2} only (3-day dropped)
 *   BR-016 — every flag captures odds at flag time and (later) at closing line
 *   BR-017 — sport_data JSON payload captures the sport-specific factor snapshot
 *   BR-018 — factors_aligned / factors_total drive tier assignment mechanically
 *   BR-008 — observation_note is now REQUIRED (empty note = "eye_test_none")
 */
return new class extends Migration
{
    public function up(): void
    {
        // -----------------------------------------------------------------
        // 1. Backfill window=3 rows down to window=2 — SSOT change requires it.
        //    Recompute window_closes_at to keep the invariant valid.
        // -----------------------------------------------------------------
        DB::table('flags')
            ->where('conversion_window_days', 3)
            ->get(['id', 'flagged_date'])
            ->each(function ($row) {
                $newClose = \Carbon\Carbon::parse($row->flagged_date)->addDays(2)->toDateString();
                DB::table('flags')
                    ->where('id', $row->id)
                    ->update([
                        'conversion_window_days' => 2,
                        'window_closes_at' => $newClose,
                    ]);
            });

        // -----------------------------------------------------------------
        // 2. Add new columns.
        // -----------------------------------------------------------------
        Schema::table('flags', function (Blueprint $t) {
            // BR-016 — odds tracking. Signed integer American odds (e.g. -110, +250, +5000).
            $t->smallInteger('odds_at_flag')->nullable()->after('conversion_window_days');
            $t->smallInteger('odds_at_close')->nullable()->after('odds_at_flag');

            // BR-017 — sport-specific factor snapshot. JSON keeps the schema
            // flexible while we settle on the final set per sport.
            $t->json('sport_data')->nullable()->after('odds_at_close');

            // BR-018 — mechanical tier assignment.
            $t->unsignedTinyInteger('factors_aligned')->nullable()->after('sport_data');
            $t->unsignedTinyInteger('factors_total')->nullable()->after('factors_aligned');
        });

        // -----------------------------------------------------------------
        // 3. Update the window CHECK on MySQL. SQLite dropped/re-created is
        //    a can of worms; the FlagService validates on write and no CHECK
        //    exists there anyway (see original migration guard).
        // -----------------------------------------------------------------
        if (DB::connection()->getDriverName() === 'mysql') {
            try {
                DB::statement('ALTER TABLE flags DROP CONSTRAINT flags_window_days_valid_chk');
            } catch (\Throwable) {
                // fresh DB may not have it — ignore
            }
            DB::statement("
                ALTER TABLE flags
                    ADD CONSTRAINT flags_window_days_valid_chk
                        CHECK (conversion_window_days IN (1, 2))
            ");
        }

        // -----------------------------------------------------------------
        // 4. Indexes for the new stats breakdowns.
        // -----------------------------------------------------------------
        Schema::table('flags', function (Blueprint $t) {
            // hit-rate by day-lag needs (user_id, verdict, verdict_date, flagged_date)
            $t->index(
                ['user_id', 'verdict', 'flagged_date', 'verdict_date'],
                'flags_user_verdict_day_lag_idx',
            );
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            try {
                DB::statement('ALTER TABLE flags DROP CONSTRAINT flags_window_days_valid_chk');
                DB::statement("
                    ALTER TABLE flags
                        ADD CONSTRAINT flags_window_days_valid_chk
                            CHECK (conversion_window_days IN (1, 2, 3))
                ");
            } catch (\Throwable) {
                // best effort
            }
        }

        Schema::table('flags', function (Blueprint $t) {
            $t->dropIndex('flags_user_verdict_day_lag_idx');
            $t->dropColumn(['odds_at_flag', 'odds_at_close', 'sport_data', 'factors_aligned', 'factors_total']);
        });
    }
};
