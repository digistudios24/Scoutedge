<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds role + subscription surface to the Breeze-default `users` table.
 *
 * Runs AFTER Breeze's original create_users_table migration and AFTER
 * 2026_09_07_000001_create_flags_table.php (flags FK only needs users(id)
 * to exist, not to have these columns).
 *
 * See docs/database/DB-DESIGN.md §4 for column semantics and the
 * (role, subscription_status) index rationale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['owner', 'subscriber'])
                ->default('subscriber')
                ->after('password');

            $table->enum('subscription_status', ['none', 'active', 'cancelled', 'past_due'])
                ->default('none')
                ->after('role');

            $table->timestamp('subscription_started_at')
                ->nullable()
                ->after('subscription_status');

            // Small table today, but the index keeps future subscriber-list
            // pagination and admin filters cheap.
            $table->index(
                ['role', 'subscription_status'],
                'users_role_subscription_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_role_subscription_idx');
            $table->dropColumn([
                'role',
                'subscription_status',
                'subscription_started_at',
            ]);
        });
    }
};
