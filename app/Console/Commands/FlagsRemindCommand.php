<?php

namespace App\Console\Commands;

use App\Mail\VerdictReminderMail;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Nightly verdict-reminder nudge. For each owner, finds flags where the
 * conversion window has closed (window_closes_at <= today) but verdict
 * is still NULL — the "you forgot to call it" set — and mails them a
 * summary before the expiry sweep at 00:05 flips those to 'expired'.
 *
 * Scheduling lives in routes/console.php.
 * Skips owners with no waiting flags (no empty inbox spam) or without
 * a verified email (Breeze contract: unverified addresses may bounce).
 */
class FlagsRemindCommand extends Command
{
    protected $signature = 'flags:remind {--dry-run : Print who would be emailed without sending}';

    protected $description = 'Nightly nudge — email each owner about flags waiting for a verdict.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $tz = config('scoutedge.timezone');
        $today = Carbon::today($tz);

        $owners = User::query()->where('role', 'owner')->get();

        if ($owners->isEmpty()) {
            $this->warn('No owners found. Nothing to remind.');
            return self::SUCCESS;
        }

        $sent = 0;
        $skipped = 0;

        foreach ($owners as $owner) {
            /** @var \Illuminate\Support\Collection<int, Flag> $waiting */
            $waiting = Flag::query()
                ->where('user_id', $owner->id)
                ->whereNull('verdict')
                ->whereDate('window_closes_at', '<=', $today)
                ->orderBy('window_closes_at')
                ->orderBy('id')
                ->get();

            if ($waiting->isEmpty()) {
                $skipped++;
                continue;
            }

            if (empty($owner->email_verified_at)) {
                $this->warn("owner={$owner->email} has {$waiting->count()} waiting flags but is unverified — skipping.");
                $skipped++;
                continue;
            }

            if ($dryRun) {
                $this->info("[dry-run] would email owner={$owner->email} flags={$waiting->count()}");
                $sent++;
                continue;
            }

            Mail::to($owner->email)->send(new VerdictReminderMail($owner, $waiting));

            $this->info("owner={$owner->email} reminded flags={$waiting->count()}");
            Log::info('flags.remind', [
                'owner_id' => $owner->id,
                'owner_email' => $owner->email,
                'flags' => $waiting->count(),
            ]);
            $sent++;
        }

        $verb = $dryRun ? 'Would send' : 'Sent';
        $this->info("{$verb} {$sent} reminder(s). Skipped {$skipped} owner(s).");

        return self::SUCCESS;
    }
}
