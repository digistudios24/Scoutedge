<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Verdict;
use App\Mail\DailyDigestMail;
use App\Models\Flag;
use App\Models\User;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\TodaySlate\TodaySlateService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * scoutedge:digest-daily — 09:00 ET morning habit-loop email.
 *
 * Pulls today's slate from each in-season sport service (MLB / NFL /
 * NHL), takes the top-3 picks ranked by that sport's score DTO
 * (hrScore / tdScore / goalScore), and includes a yesterday-outcome
 * chip when the user logged flags whose verdict landed yesterday.
 *
 * The slate services all cache (30 min); the 08:00 ET warm scheduler
 * populates those caches so this command adds zero new HTTP traffic
 * for the sports whose warms succeeded. Sports whose warm failed cold-
 * fetch on demand or fail-soft to an empty slate — see the per-sport
 * try/catch below.
 *
 * Off-season handling: a service returning [] means "no games today",
 * which drops the whole sport section from the email rather than
 * rendering an empty "0 picks" placeholder. A user whose in-season
 * sports all return [] gets no email at all.
 *
 * Fail-soft per-user: Mail::send throwing on one address logs + moves
 * on, same pattern as WeeklyDigestCommand — one bad SMTP response
 * doesn't blank the batch.
 */
class DailyDigestCommand extends Command
{
    protected $signature = 'scoutedge:digest-daily
        {--dry-run : print what would be sent, send nothing}
        {--user= : optional user id to target just one recipient}';

    protected $description = 'Sends the 09:00 ET morning digest (top-3 picks per in-season sport + yesterday chip).';

    /** @var array<string, array{emoji: string, label: string, service: class-string, score_key: string}> */
    private const SPORTS = [
        'NHL' => [
            'emoji'     => "\u{1F3D2}",      // 🏒
            'label'     => 'NHL · Anytime Goal',
            'service'   => NhlTodaySlateService::class,
            'score_key' => 'goalScore',
        ],
        'NFL' => [
            'emoji'     => "\u{1F3C8}",      // 🏈
            'label'     => 'NFL · Anytime TD',
            'service'   => NflTodaySlateService::class,
            'score_key' => 'tdScore',
        ],
        'MLB' => [
            'emoji'     => "\u{26BE}",       // ⚾
            'label'     => 'MLB · Home Run',
            'service'   => TodaySlateService::class,
            'score_key' => 'hrScore',
        ],
    ];

    public function handle(): int
    {
        if (! (bool) config('scoutedge.features.daily_digest', true)) {
            $this->warn('daily_digest feature is OFF — nothing to send.');
            return self::SUCCESS;
        }

        $tz        = config('scoutedge.timezone', 'America/New_York');
        $now       = CarbonImmutable::now($tz);
        $yesterday = $now->subDay()->toDateString();

        // Build the slate once per sport — same cached payload is reused
        // across every recipient. If a service throws (upstream API hard
        // down), the sport is simply absent from today's email batch
        // instead of flipping every send to a failure.
        $slatesBySport = $this->buildAllSlates();

        $dryRun = (bool) $this->option('dry-run');

        $query = User::query();
        if ($this->option('user')) {
            $query->where('id', (int) $this->option('user'));
        }

        $users = $query->get();
        if ($users->isEmpty()) {
            $this->warn('No users matched the digest query.');
            return self::SUCCESS;
        }

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($users as $user) {
            // NULL === opted-in (opt-OUT model). An explicit false is
            // the only state that suppresses the send.
            if ($user->email_opt_in === false) {
                $skipped++;
                continue;
            }

            try {
                $summary = $this->buildSummary($user, $slatesBySport, $yesterday, $now);
            } catch (Throwable $e) {
                report($e);
                $this->error("→ summary build failed for user {$user->id}: ".$e->getMessage());
                $failed++;
                continue;
            }

            // If nothing to say (no sport has games AND no yesterday
            // results), silently skip — never spam an empty inbox.
            if ($summary['total_picks'] === 0 && $summary['yesterday'] === null) {
                $skipped++;
                continue;
            }

            if ($dryRun) {
                $picks   = $summary['total_picks'];
                $sports  = $summary['sport_count'];
                $this->info("[dry-run] would email {$user->email} — {$picks} picks across {$sports} sports");
                continue;
            }

            try {
                Mail::to($user->email)->send(new DailyDigestMail($user, $summary));
                $sent++;
                $this->info("→ {$user->email} sent");
            } catch (Throwable $e) {
                report($e);
                Log::warning('DailyDigestCommand: send failed', [
                    'user_id' => $user->id,
                    'error'   => $e->getMessage(),
                ]);
                $this->error("→ {$user->email} FAILED: ".$e->getMessage());
                $failed++;
            }
        }

        $this->info("Daily digest run: {$sent} sent, {$skipped} skipped, {$failed} failed.");
        return self::SUCCESS;
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function buildAllSlates(): array
    {
        $out = [];
        foreach (self::SPORTS as $key => $meta) {
            try {
                /** @var object $svc */
                $svc = app($meta['service']);
                $slate = $svc->slateFor();
                $out[$key] = is_array($slate) ? $slate : [];
            } catch (Throwable $e) {
                // One sport down shouldn't blank the batch — log and
                // treat it as off-season for today.
                Log::warning('DailyDigestCommand: slate fetch failed', [
                    'sport' => $key,
                    'error' => $e->getMessage(),
                ]);
                $out[$key] = [];
            }
        }
        return $out;
    }

    /**
     * Flatten + rank + format a sport's slate into the per-email payload.
     * Only sports with at least one game AND at least one scored pick
     * contribute a block to the email.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $slatesBySport
     * @return array<string, mixed>
     */
    private function buildSummary(User $user, array $slatesBySport, string $yesterdayStr, CarbonImmutable $now): array
    {
        $sports        = [];
        $totalGames    = 0;
        $totalPicks    = 0;

        foreach (self::SPORTS as $key => $meta) {
            $slate = $slatesBySport[$key] ?? [];
            if ($slate === []) {
                continue;
            }

            $picks = $this->topPicksFor($slate, $meta['score_key'], 3);
            if ($picks === []) {
                // Games today but no scorable picks (every player's
                // score payload missing) — drop the section.
                continue;
            }

            $sports[] = [
                'key'   => $key,
                'emoji' => $meta['emoji'],
                'label' => $meta['label'],
                'picks' => $picks,
            ];
            $totalGames += count($slate);
            $totalPicks += count($picks);
        }

        $yesterday = $this->yesterdayChipFor($user, $yesterdayStr);

        return [
            'subject_date'    => $now->format('l, M j'),  // e.g. "Tuesday, Oct 7"
            'sport_count'     => count($sports),
            'total_games'     => $totalGames,
            'total_picks'     => $totalPicks,
            'sports'          => $sports,
            'yesterday'       => $yesterday,
            'unsubscribe_url' => $this->unsubscribeUrlFor($user),
        ];
    }

    /**
     * Rank every player across every game in the slate by score DESC and
     * return the top-N as a formatted picks array. Players whose score
     * payload is missing or non-numeric sort out and never appear.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array{rank:int,name:string,team:string,opponent:?string,score:int,tier:?string,context:?string}>
     */
    private function topPicksFor(array $slate, string $scoreKey, int $n): array
    {
        $flat = [];
        foreach ($slate as $game) {
            $homeTeam = (string) ($game['home_team'] ?? '');
            $awayTeam = (string) ($game['away_team'] ?? '');

            $players = $game['players'] ?? [];
            if (! is_array($players)) {
                continue;
            }

            foreach ($players as $p) {
                $scorePayload = $p[$scoreKey] ?? null;
                if (! is_array($scorePayload) || ! isset($scorePayload['score'])) {
                    continue;
                }

                $playerTeam = strtoupper((string) ($p['team'] ?? ''));
                $opponent = $p['opponent'] ?? null;
                if ($opponent === null) {
                    // MLB rows don't carry a per-player opponent — derive
                    // it from the game's home / away pair.
                    if ($playerTeam !== '' && strtoupper($homeTeam) === $playerTeam) {
                        $opponent = $awayTeam;
                    } elseif ($playerTeam !== '' && strtoupper($awayTeam) === $playerTeam) {
                        $opponent = $homeTeam;
                    }
                }

                $flat[] = [
                    'name'     => (string) ($p['name'] ?? 'Unknown'),
                    'team'     => $playerTeam !== '' ? $playerTeam : (string) ($p['team'] ?? ''),
                    'opponent' => is_string($opponent) && $opponent !== '' ? strtoupper($opponent) : null,
                    'score'    => (int) $scorePayload['score'],
                    'tier'     => isset($scorePayload['tier']) ? (string) $scorePayload['tier'] : null,
                    // Short "context" tag — surface whichever label the
                    // scoring service already computed. Email readers
                    // scan these in <2s, so one token is enough.
                    'context'  => $this->contextTagFor($scorePayload),
                ];
            }
        }

        if ($flat === []) {
            return [];
        }

        usort($flat, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $top = array_slice($flat, 0, $n);

        $rank = 1;
        foreach ($top as &$row) {
            $row = ['rank' => $rank++] + $row;
        }
        unset($row);

        return $top;
    }

    /**
     * Pull the most useful one-word context from a score payload. Each
     * sport puts a different field here:
     *   NHL goalScore.goalieTag → 'ATTACK' / 'NEUTRAL' / 'TOUGH'
     *   MLB hrScore.pitcherTag  → similar shape
     *   NFL tdScore has no tag — fall back to the tier string.
     *
     * @param  array<string, mixed>  $payload
     */
    private function contextTagFor(array $payload): ?string
    {
        foreach (['goalieTag', 'pitcherTag', 'tier'] as $k) {
            $v = $payload[$k] ?? null;
            if (is_string($v) && $v !== '') {
                return strtoupper($v);
            }
        }
        return null;
    }

    /**
     * Build the yesterday-outcome chip, or null when the user logged
     * nothing whose verdict landed yesterday. Hits + misses only —
     * 'expired' flags don't count toward the daily feedback loop,
     * matching the hit-rate denominator rules (BR-002).
     *
     * @return array{flags:int, hits:int, misses:int, rate:?float}|null
     */
    private function yesterdayChipFor(User $user, string $yesterdayStr): ?array
    {
        $rows = Flag::query()
            ->where('user_id', $user->id)
            ->whereDate('verdict_date', $yesterdayStr)
            ->whereIn('verdict', Verdict::decided())
            ->get(['verdict']);

        if ($rows->isEmpty()) {
            return null;
        }

        $hits   = $rows->where('verdict', Verdict::Hit)->count();
        $misses = $rows->where('verdict', Verdict::Miss)->count();
        $decided = $hits + $misses;

        return [
            'flags'  => $rows->count(),
            'hits'   => $hits,
            'misses' => $misses,
            'rate'   => $decided > 0 ? $hits / $decided : null,
        ];
    }

    /**
     * Resolve (and lazy-mint) the user's unsubscribe token into a full
     * URL. Older rows migrated in before this feature may still carry a
     * null token even after the backfill (edge case: a user factory
     * sidestepped the migration backfill in-session); mint and persist
     * one here so every email always has a working link.
     */
    private function unsubscribeUrlFor(User $user): string
    {
        if (empty($user->email_unsubscribe_token)) {
            $user->email_unsubscribe_token = Str::random(32);
            $user->save();
        }

        return rtrim(config('app.url'), '/')
            .'/email/unsubscribe/'
            .$user->email_unsubscribe_token;
    }
}
