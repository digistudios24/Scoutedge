<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * slate_snapshots — one row per top-8 pick that appeared on the /today
 * podium on a given date, per sport. Written nightly by `slate:snapshot`,
 * graded the following morning by `slate:grade` (hit column flips to
 * true/false once the game result is known). Backs the /yesterday
 * "did-they-cash?" page and — long term — the calibration curve on
 * /stats. Without this table the app has zero memory of what it
 * recommended, which is the #1 UX gap on a scouting log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slate_snapshots', function (Blueprint $t) {
            $t->id();
            $t->date('date')->index();                    // slate date (Y-m-d)
            $t->string('sport', 8)->index();              // 'mlb' | 'nfl'
            $t->unsignedTinyInteger('rank');              // 1..8

            // Identity
            $t->string('name', 100);
            $t->string('team', 8)->nullable();            // NYY / ATL etc.
            $t->string('position', 8)->nullable();        // DH / RB / WR ...
            $t->unsignedInteger('player_id')->nullable(); // MLB id (MLB) or ESPN athlete id (NFL)

            // Score snapshot (whatever the podium showed)
            $t->unsignedSmallInteger('score')->nullable();
            $t->string('tier', 12)->nullable();           // elite/target/watch/avoid
            $t->string('medal', 12)->nullable();          // gold/silver/bronze/... or null
            $t->decimal('team_implied', 5, 2)->nullable();

            // Matchup shorthand — for /yesterday display without a re-fetch.
            //   MLB: opposing starter name
            //   NFL: opposing defense team code
            $t->string('matchup', 60)->nullable();

            // Grading — null while pending. `hit` is the primary result;
            // extra_json can carry stat-line specifics ({"hr":2,"rbi":2}
            // for MLB, {"tds":1,"yds":73} for NFL) so the display can
            // show WHAT they did, not just YES/NO.
            $t->boolean('hit')->nullable();
            $t->json('extra_json')->nullable();
            $t->timestamp('graded_at')->nullable();

            $t->timestamps();

            // Idempotency — reruns of slate:snapshot overwrite same slot.
            $t->unique(['date', 'sport', 'rank']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slate_snapshots');
    }
};
