<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mail\WeeklyDigestMail;
use App\Models\Flag;
use App\Models\SlateSnapshot;
use App\Models\User;
use App\Services\Stats\EngineCalibrationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * flags:weekly-digest — Sunday-morning summary email for every owner.
 *
 * Aggregates the trailing 7 days of the owner's logged flags plus the
 * engine calibration numbers from slate_snapshots, then mails a single
 * digest per owner. Runs 08:00 ET Sundays per routes/console.php.
 *
 * Best-effort: a Mail::send failure logs + moves to the next user so
 * one broken address doesn't blank the whole batch.
 *
 * Silent no-op when SMTP isn't wired — Mail::send hits the configured
 * transport and returns false / throws; the try/catch logs and skips.
 * Once SMTP lands on Hostinger this command starts delivering with
 * zero code changes.
 */
class WeeklyDigestCommand extends Command
{
    protected $signature = 'flags:weekly-digest {--user= : optional user id to target just one owner (defaults to every owner)}';

    protected $description = 'Sends the Sunday weekly digest email to every owner (or a specific user id).';

    public function handle(EngineCalibrationService $calibration): int
    {
        $tz = config('app.timezone');
        $weekEnd = CarbonImmutable::now($tz);
        $weekStart = $weekEnd->subDays(7);
        $weekStartStr = $weekStart->toDateString();
        $weekEndStr   = $weekEnd->toDateString();

        $query = User::query()->where('role', 'owner');
        if ($this->option('user')) {
            $query->where('id', (int) $this->option('user'));
        }

        $users = $query->get();
        if ($users->isEmpty()) {
            $this->warn('No owner users to email.');
            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;
        foreach ($users as $user) {
            try {
                $summary = $this->buildSummary($user, $weekStart, $weekEnd, $calibration);
                Mail::to($user->email)->send(new WeeklyDigestMail($user, $summary));
                $sent++;
                $this->info("→ {$user->email} sent");
            } catch (Throwable $e) {
                report($e);
                \Log::warning('WeeklyDigestCommand: send failed', [
                    'user_id' => $user->id,
                    'error'   => $e->getMessage(),
                ]);
                $this->error("→ {$user->email} FAILED: ".$e->getMessage());
                $failed++;
            }
        }

        $this->info("Digest run: {$sent} sent, {$failed} failed.");
        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSummary(User $user, CarbonImmutable $start, CarbonImmutable $end, EngineCalibrationService $calibration): array
    {
        $flags = Flag::query()
            ->where('user_id', $user->id)
            ->whereBetween('flagged_date', [$start->toDateString(), $end->toDateString()])
            ->get(['id', 'player_name', 'sport', 'verdict', 'units_result']);

        $decided = $flags->whereNotNull('verdict')->where('verdict', '!=', 'expired');
        $hits = $decided->where('verdict', 'hit');
        $hitRate = $decided->count() > 0 ? $hits->count() / $decided->count() : null;

        $stakedRows = $decided->whereNotNull('units_result');
        $unitsResult = $stakedRows->count() > 0
            ? round($stakedRows->sum(fn ($f) => (float) $f->units_result), 2)
            : null;

        $topHit = $stakedRows->where('verdict', 'hit')->sortByDesc('units_result')->first();
        $worstMiss = $stakedRows->where('verdict', 'miss')->sortBy('units_result')->first();

        // Engine calibration — trailing 7 days per sport. Sample size can
        // be small; the email surfaces the raw rate and lets the reader
        // eyeball whether it's meaningful.
        $mlbEng = $calibration->overall('mlb', 7)['rate'];
        $nflEng = $calibration->overall('nfl', 7)['rate'];

        return [
            'flags_logged'     => $flags->count(),
            'flags_decided'    => $decided->count(),
            'hit_rate'         => $hitRate,
            'units_result'     => $unitsResult,
            'top_hit'          => $topHit ? [
                'name'  => (string) $topHit->player_name,
                'sport' => (string) $topHit->sport?->value ?? 'MLB',
                'units' => $topHit->units_result !== null ? (float) $topHit->units_result : null,
            ] : null,
            'worst_miss'       => $worstMiss ? [
                'name'  => (string) $worstMiss->player_name,
                'sport' => (string) $worstMiss->sport?->value ?? 'MLB',
                'units' => $worstMiss->units_result !== null ? (float) $worstMiss->units_result : null,
            ] : null,
            'engine_mlb_rate'  => $mlbEng,
            'engine_nfl_rate'  => $nflEng,
            'week_start'       => $start->toDateString(),
            'week_end'         => $end->toDateString(),
        ];
    }
}
