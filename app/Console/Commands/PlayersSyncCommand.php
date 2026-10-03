<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * players:sync {sport?} — pulls the active roster for the given sport from
 * an official public API and writes it to public/players/{sport}.json.
 *
 * Sources
 *   MLB — MLB StatsAPI  https://statsapi.mlb.com (no auth, free, official)
 *   NBA — ESPN feed     https://site.api.espn.com (no auth, per-team roster)
 *   NFL — ESPN feed     https://site.api.espn.com (no auth, per-team roster)
 *
 * The file layout is identical to the seeded rosters — same `_meta` block and
 * `players` array of `{name, team, pos}` — so the Alpine autocomplete
 * component keeps working with no view changes.
 *
 * The command is registered in the scheduler to run daily at 05:00 America/New_York
 * so the roster refreshes overnight with no manual step.
 */
class PlayersSyncCommand extends Command
{
    protected $signature = 'players:sync {sport? : mlb, nba, nfl, nhl, or omit for all}';

    protected $description = 'Sync active player rosters from official APIs into public/players/*.json';

    public function handle(): int
    {
        $sport = strtolower((string) $this->argument('sport')) ?: 'all';
        $sports = $sport === 'all' ? ['mlb', 'nba', 'nfl', 'nhl'] : [$sport];

        $exitOk = true;
        foreach ($sports as $s) {
            try {
                $players = match ($s) {
                    'mlb'   => $this->fetchMlb(),
                    'nba'   => $this->fetchEspn('basketball', 'nba'),
                    'nfl'   => $this->fetchEspn('football', 'nfl'),
                    'nhl'   => $this->fetchNhl(),
                    default => throw new \InvalidArgumentException("Unknown sport: {$s}"),
                };
                $this->writeJson($s, $players);
                $this->info(sprintf('%s %s: %d players', '[OK]', strtoupper($s), count($players)));
            } catch (\Throwable $e) {
                $this->error(sprintf('%s %s: %s', '[FAIL]', strtoupper($s), $e->getMessage()));
                $exitOk = false;
            }
        }

        return $exitOk ? self::SUCCESS : self::FAILURE;
    }

    // ---------- MLB ------------------------------------------------------

    /**
     * StatsAPI returns `currentTeam.id` not the abbreviation, so we fetch the
     * team directory first and map id → abbr.
     *
     * The `mlb_id` (StatsAPI `person.id`) is preserved alongside name/team/pos
     * so downstream lookups (PlayerStatsService) can query season stats,
     * game logs, and splits without a second search round-trip.
     *
     * @return array<int, array{name:string, team:string, pos:string, mlb_id:?int}>
     */
    protected function fetchMlb(): array
    {
        $season = (int) date('Y');

        $teams = Http::timeout(30)
            ->get('https://statsapi.mlb.com/api/v1/teams', [
                'sportId' => 1,
                'season'  => $season,
            ])
            ->throw()
            ->json('teams', []);

        $teamAbbr = [];
        foreach ($teams as $t) {
            if (! empty($t['id']) && ! empty($t['abbreviation'])) {
                $teamAbbr[$t['id']] = $t['abbreviation'];
            }
        }

        $people = Http::timeout(60)
            ->get('https://statsapi.mlb.com/api/v1/sports/1/players', [
                'season' => $season,
            ])
            ->throw()
            ->json('people', []);

        $out = [];
        foreach ($people as $p) {
            $name = trim((string) ($p['fullName'] ?? ''));
            if ($name === '') {
                continue;
            }
            $teamId = $p['currentTeam']['id'] ?? null;
            $abbr = $teamId ? ($teamAbbr[$teamId] ?? '') : '';
            $pos = trim((string) ($p['primaryPosition']['abbreviation'] ?? ''));
            $mlbId = isset($p['id']) && is_numeric($p['id']) ? (int) $p['id'] : null;

            $out[] = [
                'name'   => $name,
                'team'   => $abbr,
                'pos'    => $pos,
                'mlb_id' => $mlbId,
            ];
        }

        return $this->uniqueSorted($out);
    }

    // ---------- ESPN (NBA + NFL) ----------------------------------------

    /**
     * @param string $sportKey  ESPN sport key (`basketball` | `football`)
     * @param string $leagueKey ESPN league key (`nba` | `nfl`)
     * @return array<int, array{name:string, team:string, pos:string, mlb_id:?int}>
     */
    protected function fetchEspn(string $sportKey, string $leagueKey): array
    {
        $teamsResp = Http::timeout(30)
            ->get("https://site.api.espn.com/apis/site/v2/sports/{$sportKey}/{$leagueKey}/teams")
            ->throw()
            ->json();

        $teams = data_get($teamsResp, 'sports.0.leagues.0.teams', []);

        $out = [];
        foreach ($teams as $t) {
            $team   = $t['team'] ?? [];
            $teamId = $team['id'] ?? null;
            $abbr   = trim((string) ($team['abbreviation'] ?? ''));
            if (! $teamId || $abbr === '') {
                continue;
            }

            try {
                $roster = Http::timeout(30)
                    ->get("https://site.api.espn.com/apis/site/v2/sports/{$sportKey}/{$leagueKey}/teams/{$teamId}/roster")
                    ->throw()
                    ->json();
            } catch (\Throwable $e) {
                $this->warn("  {$abbr} roster fetch failed — skipped ({$e->getMessage()})");
                continue;
            }

            $athletes = data_get($roster, 'athletes', []);
            // ESPN groups by position on some leagues (NFL). Flatten either shape.
            foreach ($athletes as $group) {
                $items = isset($group['items']) && is_array($group['items'])
                    ? $group['items']
                    : [$group];
                foreach ($items as $a) {
                    $name = trim((string) ($a['fullName'] ?? ''));
                    $pos  = trim((string) ($a['position']['abbreviation'] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $out[] = [
                        'name'   => $name,
                        'team'   => $abbr,
                        'pos'    => $pos,
                        'mlb_id' => null,
                    ];
                }
            }
        }

        return $this->uniqueSorted($out);
    }

    // ---------- NHL ------------------------------------------------------

    /**
     * api-web.nhle.com `standings/now` returns every active NHL club's
     * tri-code; `roster/{abbr}/current` returns that club's active skater
     * + goalie list. Position comes from a two-letter code (C/L/R/D/G);
     * normalise to one-letter so the autocomplete UI reads it the same
     * way MLB/NFL rosters do.
     *
     * @return array<int, array{name:string, team:string, pos:string, mlb_id:?int, nhl_id?:?int}>
     */
    protected function fetchNhl(): array
    {
        $standings = Http::timeout(30)
            ->get('https://api-web.nhle.com/v1/standings/now')
            ->throw()
            ->json('standings', []);

        $teams = [];
        foreach ($standings as $row) {
            $abbr = trim((string) ($row['teamAbbrev']['default'] ?? ''));
            if ($abbr !== '') {
                $teams[$abbr] = true;
            }
        }

        $out = [];
        foreach (array_keys($teams) as $abbr) {
            try {
                $roster = Http::timeout(30)
                    ->get("https://api-web.nhle.com/v1/roster/{$abbr}/current")
                    ->throw()
                    ->json();
            } catch (\Throwable $e) {
                $this->warn("  {$abbr} roster fetch failed — skipped ({$e->getMessage()})");
                continue;
            }

            foreach (['forwards', 'defensemen', 'goalies'] as $group) {
                $skaters = is_array($roster[$group] ?? null) ? $roster[$group] : [];
                foreach ($skaters as $s) {
                    $first = trim((string) ($s['firstName']['default'] ?? ''));
                    $last  = trim((string) ($s['lastName']['default']  ?? ''));
                    $name  = trim($first.' '.$last);
                    if ($name === '') {
                        continue;
                    }
                    $pos = trim((string) ($s['positionCode'] ?? ''));
                    $nhlId = isset($s['id']) && is_numeric($s['id']) ? (int) $s['id'] : null;

                    $out[] = [
                        'name'   => $name,
                        'team'   => $abbr,
                        'pos'    => $pos,
                        'mlb_id' => null,
                        'nhl_id' => $nhlId,
                    ];
                }
            }
        }

        return $this->uniqueSorted($out);
    }

    // ---------- writer ---------------------------------------------------

    /**
     * @param array<int, array{name:string, team:string, pos:string, mlb_id?:?int}> $players
     */
    protected function writeJson(string $sport, array $players): void
    {
        $payload = [
            '_meta' => [
                'sport'      => strtoupper($sport),
                'seeded_on'  => date('Y-m-d'),
                'source'     => match ($sport) {
                    'mlb'   => 'MLB StatsAPI (statsapi.mlb.com)',
                    'nhl'   => 'NHL StatsAPI (api-web.nhle.com)',
                    default => 'ESPN public roster feed (site.api.espn.com)',
                },
                'note'       => 'Auto-synced by `php artisan players:sync '.$sport
                    .'`. Runs daily at 05:00 America/New_York via the scheduler.',
            ],
            'players' => $players,
        ];

        $path = public_path("players/{$sport}.json");
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        // Atomic write so the browser never fetches a half-written file.
        $tmp = $path.'.tmp';
        file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
        rename($tmp, $path);
    }

    /**
     * De-duplicate by (name, team) and sort by name for stable diffs.
     *
     * @param array<int, array{name:string, team:string, pos:string, mlb_id?:?int}> $in
     * @return array<int, array{name:string, team:string, pos:string, mlb_id?:?int}>
     */
    protected function uniqueSorted(array $in): array
    {
        $seen = [];
        $out  = [];
        foreach ($in as $p) {
            $key = mb_strtolower($p['name']).'|'.$p['team'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $p;
        }
        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }
}
