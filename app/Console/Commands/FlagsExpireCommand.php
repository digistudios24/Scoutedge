<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FlagService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * BR-006 — deterministic expiry sweep. Iterates every owner (Phase 1 = 1,
 * written generic for Phase 2+) and sets verdict='expired' on all their
 * active flags whose window has closed.
 *
 * The sweep + the "computed on read" definition must always agree — see
 * QUERY-PATTERNS.md §11 and the note in DB-DESIGN.md.
 */
class FlagsExpireCommand extends Command
{
    protected $signature = 'flags:expire';

    protected $description = 'Mark all overdue active flags as expired (nightly).';

    public function handle(FlagService $flags): int
    {
        $owners = User::query()->where('role', 'owner')->get();

        if ($owners->isEmpty()) {
            $this->warn('No owners found. Nothing to sweep.');
            return self::SUCCESS;
        }

        $grandTotal = 0;
        foreach ($owners as $owner) {
            $count = $flags->sweepExpiredFor($owner);
            $grandTotal += $count;

            $this->info("owner={$owner->email} expired={$count}");
            Log::info('flags.sweep', [
                'owner_id' => $owner->id,
                'owner_email' => $owner->email,
                'expired' => $count,
            ]);
        }

        $this->info("Sweep complete. Total expired: {$grandTotal}.");
        return self::SUCCESS;
    }
}
