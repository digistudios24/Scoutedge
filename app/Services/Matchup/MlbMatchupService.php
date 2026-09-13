<?php

namespace App\Services\Matchup;

use App\Data\MlbStadiums;
use App\Dtos\MlbMatchupContext;
use App\Enums\Sport;
use App\Models\Flag;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * MlbMatchupService — assembles the "tonight's matchup" panel for an MLB
 * flag.
 *
 * It pulls FOUR pieces of context from the free MLB StatsAPI, stitches them
 * into a single presentation DTO, and caches the whole bundle per
 * (flag's team, today) for 3 hours:
 *
 *   1. Today's schedule → the opponent team and probable starting pitcher.
 *   2. Pitcher's pitchArsenal → FB / SL / CH / CB usage %.
 *   3. Pitcher's season pitching line + last-4-starts gameLog → HR/9 season
 *      and HR/9 over the recent stretch (the "is he tipping HRs?" tell).
 *   4. Pitcher's LHB / RHB splits → the compact AVG / OPS block the panel
 *      shows next to the hitter-hand chip.
 *
 * Design notes:
 *   · Non-MLB flags return null immediately — no HTTP calls, no cache reads.
 *   · Any upstream failure (timeout, non-2xx, malformed JSON, no game for
 *     the team tonight, no probable pitcher yet) returns null. The panel
 *     MUST render an empty state without crashing the flag form.
 *   · The four pitcher endpoints run in parallel via Http::pool once we know
 *     the pitcher id; the schedule call has to complete first because it
 *     supplies that id.
 *   · Cache key is (team_code, YYYY-MM-DD). We deliberately do NOT key on
 *     pitcher id: if a team swaps starters between refreshes, the flag form
 *     will show yesterday's pitcher for up to 3 hours — an acceptable trade
 *     for keeping the panel snappy under repeated form opens.
 */
class MlbMatchupService
{
    /** MLB StatsAPI base URL — public, keyless. */
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    /** MLB StatsAPI sportId for the majors. */
    private const SPORT_ID_MLB = 1;

    /** Per-call HTTP timeout, seconds. Matches the task spec. */
    private const TIMEOUT_SECONDS = 8;

    /** Cache TTL for the assembled context, seconds (3 hours). */
    private const CACHE_TTL_SECONDS = 10_800;

    /** How many recent starts count as the "L4" HR/9 aggregate. */
    private const RECENT_STARTS_N = 4;

    /**
     * Normalisation table for StatsAPI's pitch-type strings. Keys are the
     * lowercased upstream values (either the shortCode or the descriptive
     * name); values are the four buckets the panel renders. Anything not in
     * this map is silently dropped — the panel only ever shows the fixed
     * four bars, so an unknown pitch would only add noise.
     *
     * @var array<string, string>
     */
    private const PITCH_BUCKETS = [
        // Fastball family
        'ff' => 'Fastball',    'fa' => 'Fastball',   'ft' => 'Fastball',
        'fc' => 'Fastball',    'si' => 'Fastball',   'sf' => 'Fastball',
        'four-seam fastball' => 'Fastball',
        'two-seam fastball'  => 'Fastball',
        'fastball'           => 'Fastball',
        'cutter'             => 'Fastball',
        'sinker'             => 'Fastball',
        'split-finger'       => 'Fastball',

        // Slider family (incl. sweeper / slurve)
        'sl' => 'Slider',      'st' => 'Slider',    'sv' => 'Slider',
        'slider' => 'Slider',
        'sweeper' => 'Slider',
        'slurve' => 'Slider',

        // Changeup family
        'ch' => 'Changeup',    'fs' => 'Changeup',
        'changeup' => 'Changeup',
        'change-up' => 'Changeup',

        // Curveball family
        'cu' => 'Curveball',   'kc' => 'Curveball', 'cs' => 'Curveball', 'eph' => 'Curveball',
        'curveball' => 'Curveball',
        'knuckle curve' => 'Curveball',
        'slow curve' => 'Curveball',
    ];

    /**
     * Fetch the matchup context for the given MLB flag.
     *
     * Returns null when:
     *   · the flag's sport is not MLB
     *   · the flag has no team assigned (we need it to find the game)
     *   · today's schedule has no game for that team
     *   · the game has no probable starting pitcher yet
     *   · any upstream call throws or returns non-2xx
     *
     * Never throws — the caller is a Livewire panel that must degrade
     * gracefully to a "matchup data unavailable" empty state.
     */
    public function forFlag(Flag $flag): ?MlbMatchupContext
    {
        $sport = $flag->sport instanceof \BackedEnum ? $flag->sport->value : (string) $flag->sport;

        if ($sport !== Sport::MLB->value) {
            return null;
        }

        $team = trim((string) ($flag->team ?? ''));
        if ($team === '') {
            return null;
        }

        $today = CarbonImmutable::now()->format('Y-m-d');

        $cacheKey = sprintf('matchup:mlb:%s:%s', strtoupper($team), $today);

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($team, $today, $flag) {
            return $this->fetch($team, $today, $flag);
        });
    }

    // ---- internals -------------------------------------------------------

    /**
     * Assemble the context: schedule call first, then the pitcher pool.
     */
    private function fetch(string $flagTeam, string $date, Flag $flag): ?MlbMatchupContext
    {
        $game = $this->findGameForTeam($flagTeam, $date);
        if ($game === null) {
            return null;
        }

        $opponent = $game['opponent_abbr'];
        $pitcherId = $game['starter_id'];
        $pitcherName = $game['starter_name'];
        $pitcherHand = $game['starter_hand'];
        $homeTeamAbbr = $game['home_abbr'];

        // Even when the pitcher id is missing we can still surface opponent
        // + park index — those are useful on their own for early-morning
        // form fills where the probable hasn't been announced yet.
        if ($pitcherId === null) {
            return new MlbMatchupContext(
                opponent_team_abbr: $opponent,
                starter_name:       null,
                starter_hand:       null,
                pitch_mix:          [],
                season_hr9:         null,
                l4_hr9:             null,
                vs_lhb:             null,
                vs_rhb:             null,
                park_hr_index:      MlbStadiums::parkHrIndex($homeTeamAbbr),
            );
        }

        $season = (int) date('Y');

        try {
            /**
             * @var array<string, Response|Throwable> $responses
             */
            $responses = Http::pool(fn (Pool $pool) => [
                $pool->as('season')
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(self::MLB_BASE."/people/{$pitcherId}/stats", [
                        'stats'  => 'season',
                        'season' => $season,
                        'group'  => 'pitching',
                    ]),
                $pool->as('arsenal')
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(self::MLB_BASE."/people/{$pitcherId}/stats", [
                        'stats'  => 'pitchArsenal',
                        'season' => $season,
                        'group'  => 'pitching',
                    ]),
                $pool->as('gameLog')
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(self::MLB_BASE."/people/{$pitcherId}/stats", [
                        'stats'  => 'gameLog',
                        'season' => $season,
                        'group'  => 'pitching',
                    ]),
                $pool->as('splits')
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(self::MLB_BASE."/people/{$pitcherId}/stats", [
                        'stats'    => 'statSplits',
                        'season'   => $season,
                        'group'    => 'pitching',
                        'sitCodes' => 'vl,vr',
                    ]),
            ]);
        } catch (Throwable $e) {
            Log::warning('MlbMatchupService: pitcher pool HTTP failed', [
                'pitcher_id' => $pitcherId,
                'flag_id'    => $flag->id ?? null,
                'error'      => $e->getMessage(),
            ]);
            return null;
        }

        $seasonStat = $this->firstSplitStat($responses['season'] ?? null);
        $arsenal    = $this->buildPitchMix($responses['arsenal'] ?? null);
        $l4Hr9      = $this->recentHr9($responses['gameLog'] ?? null, self::RECENT_STARTS_N);
        $splits     = $this->splitsByCode($responses['splits'] ?? null);

        return new MlbMatchupContext(
            opponent_team_abbr: $opponent,
            starter_name:       $pitcherName,
            starter_hand:       $pitcherHand,
            pitch_mix:          $arsenal,
            season_hr9:         $this->parseSeasonHr9($seasonStat),
            l4_hr9:             $l4Hr9,
            vs_lhb:             $this->formatSplitBlock($splits['vl'] ?? null),
            vs_rhb:             $this->formatSplitBlock($splits['vr'] ?? null),
            park_hr_index:      MlbStadiums::parkHrIndex($homeTeamAbbr),
        );
    }

    /**
     * Query the schedule endpoint for today and pick the game whose
     * home OR away abbreviation equals $flagTeam. Returns the resolved
     * opponent + probable-pitcher fields, or null on any failure.
     *
     * @return array{
     *     opponent_abbr: string,
     *     home_abbr: string,
     *     starter_id: ?int,
     *     starter_name: ?string,
     *     starter_hand: ?string
     * }|null
     */
    private function findGameForTeam(string $flagTeam, string $date): ?array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::MLB_BASE.'/schedule', [
                    'sportId' => self::SPORT_ID_MLB,
                    'date'    => $date,
                    // hydrate probable pitcher w/ handedness so we only need
                    // one round trip for the whole schedule step.
                    'hydrate' => 'probablePitcher(note),team',
                ]);
        } catch (Throwable $e) {
            Log::warning('MlbMatchupService: schedule HTTP failed', [
                'team'  => $flagTeam,
                'date'  => $date,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $dates = data_get($response->json(), 'dates', []);
        if (! is_array($dates)) {
            return null;
        }

        $needle = strtoupper($flagTeam);

        foreach ($dates as $day) {
            $games = data_get($day, 'games', []);
            if (! is_array($games)) {
                continue;
            }

            foreach ($games as $game) {
                $away = strtoupper((string) data_get($game, 'teams.away.team.abbreviation', ''));
                $home = strtoupper((string) data_get($game, 'teams.home.team.abbreviation', ''));

                if ($away !== $needle && $home !== $needle) {
                    continue;
                }

                // The opposing pitcher is on the OTHER team's side.
                $side = ($home === $needle) ? 'away' : 'home';

                $starterId = data_get($game, "teams.{$side}.probablePitcher.id");
                $starterName = data_get($game, "teams.{$side}.probablePitcher.fullName");
                $starterHand = data_get($game, "teams.{$side}.probablePitcher.pitchHand.code");

                return [
                    'opponent_abbr' => $side === 'away' ? $away : $home,
                    'home_abbr'     => $home ?: $needle,
                    'starter_id'    => is_numeric($starterId) ? (int) $starterId : null,
                    'starter_name'  => is_string($starterName) && $starterName !== '' ? $starterName : null,
                    'starter_hand'  => in_array($starterHand, ['L', 'R'], true) ? $starterHand : null,
                ];
            }
        }

        return null;
    }

    /**
     * Build the up-to-4-row pitch-mix from a pitchArsenal response. Each
     * upstream row carries a pitch type + a `percentage`. We collapse the
     * long StatsAPI vocabulary into four buckets (see PITCH_BUCKETS) and
     * sum percentages per bucket, then return them in the panel's fixed
     * display order (Fastball → Slider → Changeup → Curveball).
     *
     * Returns an empty array on any failure so the panel can render a
     * "mix unavailable" line without exploding.
     *
     * @return array<int, array{pitch: string, usage_pct: float}>
     */
    private function buildPitchMix(mixed $resp): array
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return [];
        }

        $splits = data_get($resp->json(), 'stats.0.splits', []);
        if (! is_array($splits) || $splits === []) {
            return [];
        }

        $totals = ['Fastball' => 0.0, 'Slider' => 0.0, 'Changeup' => 0.0, 'Curveball' => 0.0];

        foreach ($splits as $s) {
            $stat = $s['stat'] ?? [];
            if (! is_array($stat)) {
                continue;
            }

            $bucket = $this->bucketPitchType($stat);
            if ($bucket === null) {
                continue;
            }

            $pct = $this->parsePercentage($stat['percentage'] ?? null);
            if ($pct === null) {
                continue;
            }

            $totals[$bucket] += $pct;
        }

        $rows = [];
        foreach ($totals as $pitch => $sum) {
            if ($sum <= 0) {
                continue;
            }
            $rows[] = [
                'pitch'     => $pitch,
                'usage_pct' => round($sum, 1),
            ];
        }

        return $rows;
    }

    /**
     * Map a pitchArsenal `stat` row to one of the four rendered buckets.
     * StatsAPI can carry the pitch type in several fields depending on
     * season — check each in turn.
     *
     * @param  array<string, mixed>  $stat
     */
    private function bucketPitchType(array $stat): ?string
    {
        $candidates = [
            $stat['type']              ?? null,       // e.g. {code:'FF', description:'Four-Seam Fastball'}
            $stat['pitchType']         ?? null,
            $stat['pitchTypeShortName']?? null,
            $stat['pitchTypeCode']     ?? null,
            $stat['pitchTypeName']     ?? null,
        ];

        foreach ($candidates as $c) {
            if (is_array($c)) {
                // Try both code and description within the nested shape.
                $code = strtolower((string) ($c['code'] ?? ''));
                $desc = strtolower((string) ($c['description'] ?? ''));
                if (isset(self::PITCH_BUCKETS[$code])) {
                    return self::PITCH_BUCKETS[$code];
                }
                if (isset(self::PITCH_BUCKETS[$desc])) {
                    return self::PITCH_BUCKETS[$desc];
                }
            } elseif (is_string($c) && $c !== '') {
                $key = strtolower($c);
                if (isset(self::PITCH_BUCKETS[$key])) {
                    return self::PITCH_BUCKETS[$key];
                }
            }
        }

        return null;
    }

    /**
     * Parse an arsenal percentage. StatsAPI historically returns either a
     * decimal ('0.462') or a string percent ('46.2%'); normalise to a
     * 0..100 float.
     */
    private function parsePercentage(mixed $raw): ?float
    {
        if ($raw === null) {
            return null;
        }

        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '' || $raw === '-.--') {
                return null;
            }
            if (str_ends_with($raw, '%')) {
                $raw = rtrim($raw, '%');
            }
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $v = (float) $raw;

        // Values ≤ 1 are decimals (0.462 = 46.2%); values > 1 are percents.
        return $v <= 1.0 ? $v * 100.0 : $v;
    }

    /**
     * Aggregate the last N game-log rows into an HR/9 rate:
     *   HR/9 = (HR × 9) / IP
     *
     * Returns null when the log carries no rows, less than 1 IP total, or
     * when StatsAPI shapes the numeric fields unexpectedly.
     */
    private function recentHr9(mixed $resp, int $n): ?float
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return null;
        }

        $splits = data_get($resp->json(), 'stats.0.splits', []);
        if (! is_array($splits) || $splits === []) {
            return null;
        }

        // StatsAPI returns chronological order; take the last N.
        $tail = array_slice($splits, -$n);

        $hr = 0;
        $outs = 0;

        foreach ($tail as $s) {
            $stat = $s['stat'] ?? [];
            if (! is_array($stat)) {
                continue;
            }
            $hr   += (int)   ($stat['homeRuns'] ?? 0);
            $outs += $this->inningsPitchedToOuts($stat['inningsPitched'] ?? null);
        }

        if ($outs <= 0) {
            return null;
        }

        $ip = $outs / 3.0;
        return round(($hr * 9.0) / $ip, 2);
    }

    /**
     * Convert MLB's baseball IP notation (e.g. "6.1" = six-and-one-third)
     * to whole outs. "6.1" → 19 outs, "6.2" → 20 outs, "6.0" → 18 outs.
     */
    private function inningsPitchedToOuts(mixed $ip): int
    {
        if ($ip === null || $ip === '') {
            return 0;
        }

        // Numeric input: assume whole innings and translate directly.
        if (is_int($ip) || is_float($ip)) {
            // Could be "6.1" stringly-typed as float 6.1 — same math still
            // applies via the string branch below, so cast and defer.
            $ip = (string) $ip;
        }

        if (! is_string($ip)) {
            return 0;
        }

        $ip = trim($ip);
        if ($ip === '' || ! preg_match('/^-?\d+(\.\d+)?$/', $ip)) {
            return 0;
        }

        [$whole, $frac] = explode('.', $ip . '.0');
        $whole = (int) $whole;
        $frac  = (int) $frac;

        // Baseball fractions are strictly 0, 1, 2 (thirds). Anything else
        // is malformed StatsAPI data — clamp to 0 rather than pretend.
        if ($frac < 0 || $frac > 2) {
            $frac = 0;
        }

        return $whole * 3 + $frac;
    }

    /**
     * Read HR/9 off the season pitching stat block. StatsAPI exposes it as
     * `homeRunsPer9`, sometimes as string ('1.23'), sometimes float.
     *
     * @param  array<string, mixed>|null  $stat
     */
    private function parseSeasonHr9(?array $stat): ?float
    {
        if ($stat === null) {
            return null;
        }

        $raw = $stat['homeRunsPer9'] ?? null;
        if ($raw === null || $raw === '' || $raw === '-.--') {
            return null;
        }

        return is_numeric($raw) ? round((float) $raw, 2) : null;
    }

    /**
     * Pull `stats.0.splits.0.stat` from a StatsAPI response — the canonical
     * shape for season / statSplits endpoints.
     *
     * @return array<string, mixed>|null
     */
    private function firstSplitStat(mixed $resp): ?array
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return null;
        }

        $stat = data_get($resp->json(), 'stats.0.splits.0.stat');

        return is_array($stat) ? $stat : null;
    }

    /**
     * Index statSplits response by split.code (vl / vr) → stat.
     *
     * @return array<string, array<string, mixed>>
     */
    private function splitsByCode(mixed $resp): array
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return [];
        }

        $splits = data_get($resp->json(), 'stats.0.splits', []);
        if (! is_array($splits)) {
            return [];
        }

        $out = [];
        foreach ($splits as $s) {
            $code = data_get($s, 'split.code');
            $stat = $s['stat'] ?? null;
            if (is_string($code) && is_array($stat)) {
                $out[strtolower($code)] = $stat;
            }
        }

        return $out;
    }

    /**
     * Format a pitcher-vs-hand split block into the {avg, ops, hr9} strings
     * the view echoes directly.
     *
     * @param  array<string, mixed>|null  $stat
     * @return array<string, string>|null
     */
    private function formatSplitBlock(?array $stat): ?array
    {
        if ($stat === null) {
            return null;
        }

        $out = [];

        $avg = $stat['avg'] ?? null;
        if (is_string($avg) && $avg !== '') {
            $out['avg'] = $avg;
        } elseif (is_numeric($avg)) {
            $out['avg'] = $this->formatRate((float) $avg);
        }

        $ops = $stat['ops'] ?? null;
        if (is_string($ops) && $ops !== '') {
            $out['ops'] = $ops;
        } elseif (is_numeric($ops)) {
            $out['ops'] = $this->formatRate((float) $ops);
        }

        if (isset($stat['homeRunsPer9']) && is_numeric($stat['homeRunsPer9'])) {
            $out['hr9'] = number_format((float) $stat['homeRunsPer9'], 2, '.', '');
        }

        return $out === [] ? null : $out;
    }

    /**
     * Baseball-style rate: ".287", ".922". No leading zero, three digits.
     */
    private function formatRate(float $v): string
    {
        $s = number_format(round($v, 3), 3, '.', '');
        return ($s !== '' && $s[0] === '0') ? substr($s, 1) : $s;
    }
}
