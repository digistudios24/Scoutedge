<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Adds email-opt-in surface for the Daily Morning Digest.
 *
 * Opt-OUT model: `email_opt_in` defaults to true for every user — the
 * cheapest growth loop ships subscribed by default, with a one-click
 * unsubscribe link in every email that flips the flag off.
 *
 * `email_unsubscribe_token` is the unguessable token baked into that
 * link. Backfilled per-row for every existing user so legacy accounts
 * get a working unsubscribe URL without a second migration.
 *
 * See routes/web.php `/email/unsubscribe/{token}` for the token's one
 * consumer, and `routes/console.php` for the 09:00 ET send schedule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('email_opt_in')
                ->nullable()
                ->default(true)
                ->after('subscription_started_at');

            $table->string('email_unsubscribe_token', 64)
                ->nullable()
                ->unique('users_email_unsubscribe_token_uq')
                ->after('email_opt_in');
        });

        // Backfill: existing users become opted-in with a token. Doing
        // this per-row (not a bulk UPDATE) is required to generate a
        // distinct Str::random(32) per user. Small table (owners +
        // early subscribers only) so the per-row write is cheap.
        $ids = DB::table('users')->pluck('id');
        foreach ($ids as $id) {
            DB::table('users')
                ->where('id', $id)
                ->update([
                    'email_opt_in' => true,
                    'email_unsubscribe_token' => Str::random(32),
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_email_unsubscribe_token_uq');
            $table->dropColumn(['email_opt_in', 'email_unsubscribe_token']);
        });
    }
};
