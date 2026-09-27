<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add lightweight bankroll tracking to flags.
 *
 *   units_staked  — how many "units" the owner staked on this flag.
 *                   Default 1.00 so historical flags read as 1u each.
 *                   Nullable = "no stake tracked" (before the feature
 *                   shipped, or for practice flags).
 *
 *   units_result  — computed at verdict time from odds_at_flag +
 *                   units_staked:
 *                     hit  → +units_staked * (payout_multiplier)
 *                     miss → -units_staked
 *                   Payout multiplier:
 *                     +150 → 1.50
 *                     -110 → 0.909…
 *                   Written by FlagService::updateVerdict when hit /
 *                   miss lands and odds_at_flag is present.
 *
 * Backward compatible — every existing flag reads null for units_result
 * so PersonalStats aggregators skip them until the field is populated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flags', function (Blueprint $t) {
            $t->decimal('units_staked', 6, 2)->nullable()->default(1.00)->after('odds_at_close');
            $t->decimal('units_result', 8, 2)->nullable()->after('units_staked');
        });
    }

    public function down(): void
    {
        Schema::table('flags', function (Blueprint $t) {
            $t->dropColumn(['units_staked', 'units_result']);
        });
    }
};
