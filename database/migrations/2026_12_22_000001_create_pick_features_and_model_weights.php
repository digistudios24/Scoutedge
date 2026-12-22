<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * pick_features: every scored player on a slate with the raw value of each
 * signal, graded the next morning. Training data for the weight learner and
 * an unbiased calibration set (slate_snapshots only keeps the top 8).
 *
 * model_weights: the learned per-signal multipliers, one row per sport.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pick_features', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('sport', 8);
            $table->unsignedBigInteger('player_id');
            $table->string('name');
            $table->string('team', 8)->nullable();
            $table->string('position', 4)->nullable();
            $table->string('matchup', 16)->nullable();
            $table->unsignedTinyInteger('score');
            $table->float('prob')->nullable();
            $table->json('features');
            $table->boolean('played')->nullable();
            $table->boolean('hit')->nullable();
            $table->timestamp('graded_at')->nullable();
            $table->timestamps();

            $table->unique(['date', 'sport', 'player_id']);
            $table->index(['sport', 'date']);
        });

        Schema::create('model_weights', function (Blueprint $table) {
            $table->id();
            $table->string('sport', 8)->unique();
            $table->json('weights');
            $table->unsignedInteger('samples');
            $table->float('hit_rate');
            $table->float('holdout_logloss');
            $table->float('baseline_logloss');
            $table->timestamp('fitted_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_weights');
        Schema::dropIfExists('pick_features');
    }
};
