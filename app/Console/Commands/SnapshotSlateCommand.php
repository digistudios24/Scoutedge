<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SlateSnapshot;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\TodaySlate\TodaySlateService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * slate:snapshot — freezes tonight's top-8 podium into slate_snapshots so
 * we can grade + display it tomorrow. Without this the app has zero
 * memory of what it recommended, and the /yesterday page is impossible.
 *
 * Runs by scheduler at 23:30 America/New_York:
 *   · MLB nightly
 *   · NFL after Thursday / Sunday / Monday game windows
 *
 * Idempotent: reruns UPSERT on (date, sport, rank) so hitting the
 * command twice on the same day is a no-op / refresh, never a duplicate.
 *
 * Reads whatever's in the CURRENT cache (30-minute TTL). Assumes an
 * earlier slate:warm populated it — if the cache is cold the command
 * still triggers the fetch, which is slow but safe.
 */
class SnapshotSlateCommand extends Command
{
    protected $signature = 'slate:snapshot {--sport=mlb} {--date=}';

    protected $description = 'Freezes today\'s top-8 podium into slate_snapshots for later grading.';

    public function handle(): int
    {
        $sport = strtolower((string) $this->option('sport'));
        $dateOpt = (string) ($this->option('date') ?? '');
        $target = $dateOpt !== ''
            ? CarbonImmutable::parse($dateOpt)
            : CarbonImmutable::now(config('app.timezone'));

        $this->info("Snapshotting {$sport} slate for ".$target->toDateString());

        try {
            $slate = match ($sport) {
                'nba'   => app(\App\Services\NbaTodaySlate\NbaTodaySlateService::class)->slateFor($target),
                'nfl'   => app(NflTodaySlateService::class)->slateFor($target),
                'nhl'   => app(\App\Services\NhlTodaySlate\NhlTodaySlateService::class)->slateFor($target),
                default => app(TodaySlateService::class)->slateFor($target),
            };
        } catch (Throwable $e) {
            $this->error('Snapshot failed to load slate: '.$e->getMessage());
            report($e);
            return self::FAILURE;
        }

        if (! is_array($slate) || $slate === []) {
            $this->warn('No slate to snapshot — /today would have shown an empty state today.');
            return self::SUCCESS;
        }

        // Flatten every game's player list into one array and take the
        // top-8 by score DESC — mirrors Today::topPicks() exactly so the
        // snapshot matches what the podium showed.
        $flat = [];
        foreach ($slate as $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $player) {
                if (! is_array($player)) {
                    continue;
                }
                $player['_game'] = $game;
                $flat[] = $player;
            }
        }

        usort($flat, function ($a, $b) use ($sport) {
            $as = $this->scoreOf($a, $sport);
            $bs = $this->scoreOf($b, $sport);
            return ($bs ?? -1) <=> ($as ?? -1);
        });

        // Dedupe by player id — same fix as Today::topPicks() so a
        // doubleheader doesn't put one hitter twice on the podium.
        $seen  = [];
        $dedup = [];
        foreach ($flat as $p) {
            $id = (int) ($p['mlb_id'] ?? $p['espn_id'] ?? $p['nhl_id'] ?? $p['nba_id'] ?? 0);
            if ($id > 0) {
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
            }
            $dedup[] = $p;
        }
        $top = array_slice($dedup, 0, 8);

        // CRITICAL: the slate's actual game date is NOT the day the command
        // ran. NflTodaySlateService (and the other sport slates) roll forward
        // from the invocation day to the next date with games — on Friday,
        // the service returns Sunday's slate. Previously the snapshot stamped
        // today's date on every row, which left the grader looking for
        // scoring plays on a day no games were played (every pick marked
        // "miss" against zero events). We now derive the snapshot date from
        // the first game's game_date so the grader looks up the right day.
        //
        // Fallback for sports or old game shapes that don't carry game_date:
        // the invocation date, preserving the previous behaviour.
        $gameDate = null;
        foreach ($slate as $game) {
            $candidate = is_string($game['game_date'] ?? null) ? trim($game['game_date']) : '';
            if ($candidate !== '') {
                $gameDate = $candidate;
                break;
            }
        }
        $dateStr = $gameDate ?: $target->toDateString();
        $written = 0;

        foreach ($top as $rank => $p) {
            $rank1 = $rank + 1;

            SlateSnapshot::updateOrCreate(
                ['date' => $dateStr, 'sport' => $sport, 'rank' => $rank1],
                $this->rowFor($sport, $p),
            );
            $written++;
        }

        $this->info("Snapshotted {$written} picks for {$sport} on {$dateStr}.");
        return self::SUCCESS;
    }

    private function scoreOf(array $player, string $sport): ?int
    {
        $node = match ($sport) {
            'nba'   => $player['nbaScore']  ?? null,
            'nfl'   => $player['tdScore']   ?? null,
            'nhl'   => $player['goalScore'] ?? null,
            default => $player['hrScore']   ?? null,
        };
        if (! is_array($node)) {
            return null;
        }
        return isset($node['score']) ? (int) $node['score'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFor(string $sport, array $p): array
    {
        $game = is_array($p['_game'] ?? null) ? $p['_game'] : [];

        if ($sport === 'nfl') {
            $scoreNode = is_array($p['tdScore'] ?? null) ? $p['tdScore'] : [];
            $matchup = (string) ($p['opponent'] ?? '');
            $matchup = $matchup !== '' ? $matchup.' D' : null;
            return [
                'name'         => (string) ($p['name'] ?? ''),
                'team'         => (string) ($p['team'] ?? '') ?: null,
                'position'     => (string) ($p['position'] ?? '') ?: null,
                'player_id'    => isset($p['espn_id']) ? (int) $p['espn_id'] : null,
                'score'        => isset($scoreNode['score']) ? (int) $scoreNode['score'] : null,
                'tier'         => $scoreNode['tier'] ?? null,
                'medal'        => $scoreNode['medal'] ?? null,
                'team_implied' => isset($p['team_implied']) ? (float) $p['team_implied'] : null,
                'matchup'      => $matchup,
            ];
        }

        if ($sport === 'nba') {
            // NBA v1 — no matchup field (no confirmed defender assignment
            // in ESPN's public feed); the pick-card drawer handles that
            // honestly instead of inventing one.
            $scoreNode = is_array($p['nbaScore'] ?? null) ? $p['nbaScore'] : [];
            return [
                'name'         => (string) ($p['name'] ?? ''),
                'team'         => (string) ($p['team'] ?? '') ?: null,
                'position'     => (string) ($p['position'] ?? '') ?: null,
                'player_id'    => isset($p['nba_id']) ? (int) $p['nba_id'] : null,
                'score'        => isset($scoreNode['score']) ? (int) $scoreNode['score'] : null,
                'tier'         => $scoreNode['tier'] ?? null,
                'medal'        => $scoreNode['medal'] ?? null,
                'team_implied' => null,
                'matchup'      => null,
            ];
        }

        if ($sport === 'nhl') {
            $scoreNode = is_array($p['goalScore'] ?? null) ? $p['goalScore'] : [];
            // Matchup for NHL = opposing goalie name, when known.
            $isHome = (bool) ($p['is_home'] ?? false);
            $oppGoalie = $isHome ? ($game['away_goalie'] ?? null) : ($game['home_goalie'] ?? null);
            $matchup = is_array($oppGoalie) ? ('vs '.(string) ($oppGoalie['name'] ?? '')) : null;
            return [
                'name'         => (string) ($p['name'] ?? ''),
                'team'         => (string) ($p['team'] ?? '') ?: null,
                'position'     => (string) ($p['position'] ?? '') ?: null,
                'player_id'    => isset($p['nhl_id']) ? (int) $p['nhl_id'] : null,
                'score'        => isset($scoreNode['score']) ? (int) $scoreNode['score'] : null,
                'tier'         => $scoreNode['tier'] ?? null,
                'medal'        => $scoreNode['medal'] ?? null,
                'team_implied' => isset($p['team_implied']) ? (float) $p['team_implied'] : null,
                'matchup'      => $matchup,
            ];
        }

        // MLB
        $scoreNode = is_array($p['hrScore'] ?? null) ? $p['hrScore'] : [];
        $team = strtoupper((string) ($p['team'] ?? ''));
        $homeCode = strtoupper((string) ($game['home_team'] ?? ''));
        $isHome = $homeCode !== '' && $team === $homeCode;
        $starter = $isHome ? ($game['starter_away'] ?? null) : ($game['starter_home'] ?? null);
        return [
            'name'         => (string) ($p['name'] ?? ''),
            'team'         => $team ?: null,
            'position'     => (string) ($p['position'] ?? '') ?: null,
            'player_id'    => isset($p['mlb_id']) ? (int) $p['mlb_id'] : null,
            'score'        => isset($scoreNode['score']) ? (int) $scoreNode['score'] : null,
            'tier'         => $scoreNode['tier'] ?? null,
            'medal'        => $scoreNode['medal'] ?? null,
            'team_implied' => isset($p['team_implied']) ? (float) $p['team_implied'] : null,
            'matchup'      => is_string($starter) && $starter !== '' ? 'vs '.$starter : null,
        ];
    }
}
