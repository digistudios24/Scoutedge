<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The public verified track record.
 *
 * record_days: one row per sport per game date, written once when that
 * day's picks lock before the first game and never rewritten. `hash` is
 * the SHA-256 of the canonical pick list (see TrackRecordService).
 *
 * record_picks: the locked picks for a day: the top 8 by model chance
 * (kind 'top') and the 3-leg one-per-game parlay (kind 'parlay'). Only
 * the result columns change after lock, when the box scores are final.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_days', function (Blueprint $table) {
            $table->id();
            $table->string('sport', 8);
            $table->date('date');
            $table->timestamp('locked_at');
            $table->timestamp('first_game_at')->nullable();
            $table->unsignedSmallInteger('games');
            $table->char('hash', 64);
            $table->string('parlay_result', 8)->nullable(); // hit | miss | void
            $table->timestamp('graded_at')->nullable();
            $table->timestamps();

            $table->unique(['sport', 'date']);
        });

        Schema::create('record_picks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_day_id')->constrained('record_days')->cascadeOnDelete();
            $table->string('kind', 8); // top | parlay
            $table->unsignedTinyInteger('rank');
            $table->unsignedBigInteger('player_id');
            $table->string('name');
            $table->string('team', 8)->nullable();
            $table->string('position', 4)->nullable();
            $table->string('matchup', 16)->nullable();
            $table->string('game_time', 16)->nullable();
            $table->string('tier', 12)->nullable();
            $table->float('prob');
            $table->string('result', 8)->nullable(); // hit | miss | void
            $table->unsignedTinyInteger('stat')->nullable(); // goals / TDs scored
            $table->timestamps();

            $table->index(['record_day_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_picks');
        Schema::dropIfExists('record_days');
    }
};
