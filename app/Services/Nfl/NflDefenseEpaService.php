<?php

declare(strict_types=1);

namespace App\Services\Nfl;

use App\Dtos\NflDefenseEpa;
use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NflDefenseEpaService — grades the opposing defense's EPA/play allowed vs
 * the player's position phase, for the pick-analysis drawer's
 * "Opponent Defense · EPA" section and a small TdScore nudge.
 *
 * EPA/play (expected points added per play, allowed) is the modern public-
 * stat default for defensive quality. The Rudebets-style "rank" we already
 * expose (NflDefenseService) treats rank-5 and rank-10 the same; EPA
 * quantifies HOW much tougher a top-5 unit really is than a middling one.
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * ESPN's free public feeds do NOT ship per-position EPA/play on the byteam
 * endpoint — the aggregated feed carries yards and TDs allowed, nothing
 * play-level. As authorised by the feature spec, this service therefore
 * DEGRADES to a yards-allowed proxy derived from the SAME byteam payload
 * NflMatchupService + NflDefenseService hit:
 *
 *     proxy_epa = (team_opp_ypg - lg_avg_opp_ypg) / plays_per_game * 0.07
 *
 * where plays_per_game is 35 for the passing phase (WR / TE / QB) and 25
 * for the rushing phase (RB), and 0.07 is the public yards-per-play →
 * EPA-per-play conversion constant. The result lands in the same
 * roughly-[-0.15, +0.15] range real EPA/play allowed hits, and preserves
 * the sign convention (negative = good defense).
 *
 * Every DTO emitted via the proxy path carries sourceLabel =
 * "proxy · yards-allowed composite" so the drawer suffixes its eyebrow with
 * " · proxy" (same pattern as NflUsageTrendService). This is the right
 * failure mode — label the compromise, don't hide it.
 * =============================================================================
 *
 * Pool semantics: ESPN's byteam endpoint ships ALL 32 teams in one payload,
 * so even the "many" code path only costs ONE HTTP call per phase on cold
 * cache. The service exposes fetchMany() anyway so NflTodaySlateService can
 * pre-warm the whole slate's (team, position) pairs with the same chunk-of-
 * 12 pattern NflUsageTrendService::fetchMany uses — the chunking is a no-op
 * for one-request-per-phase workloads but keeps the surface uniform.
 *
 * Failure envelope: unknown team / position, HTTP error, non-2xx, malformed
 * JSON, or an empty byteam → null. Never throws.
 */
class NflDefenseEpaService
{
    /** Same league-wide byteam endpoint NflDefenseService + NflMatchupService hit. */
    private const BYTEAM_API = 'https://site.web.api.espn.com/apis/common/v3/sports/football/nfl/statistics/byteam';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** 6 hours — matches the UsageTrend TTL. Team defense doesn't move hourly. */
    private const CACHE_TTL_SECONDS = 21_600;

    /**
     * Position → phase routing. Receivers / passers care about the opponent's
     * pass defense; running backs care about rush defense.
     *
     * phase picks which "Opponent {Category}" block to read on the byteam
     * payload and which plays-per-game denominator to use when converting
     * yards-per-game → yards-per-play → EPA/play.
     */
    private const POSITION_PHASE = [
        'QB' => 'passing',
        'WR' => 'passing',
        'TE' => 'passing',
        'RB' => 'rushing',
    ];

    /**
     * Phase → NFL league-average plays per team per game (public figures,
     * rounded). Used only as a denominator for the ypg → ypp conversion;
     * tuning these within ±3 doesn't change the difficulty-tag assignment
     * (tag thresholds are relative to league avg which drifts with the
     * same denominator).
     */
    private const PLAYS_PER_GAME = [
        'passing' => 35.0,
        'rushing' => 25.0,
    ];

    /**
     * Yards-per-play → EPA-per-play conversion constant. Published public
     * modeller approximation; small enough that even a 50-ypg defense gap
     * only moves EPA by about 0.10 (which matches real NFL spread).
     */
    private const YPP_TO_EPA = 0.07;

    /** The exact "names" column alias set we scan for inside each category. */
    private const YPG_NAME_ALIASES = [
        'passing' => ['passingYardsPerGame', 'yardsPerGame', 'netPassingYardsPerGame'],
        'rushing' => ['rushingYardsPerGame', 'yardsPerGame', 'rushingYards'],
    ];

    /**
     * Difficulty tag thresholds (deltas from league avg EPA/play allowed).
     *
     *   · BRUTAL : EPA ≤ lgAvg − 0.08   (top-5 defense territory — avoid)
     *   · TOUGH  : EPA ≤ lgAvg − 0.03   (above-average — capped upside)
     *   · NEUTRAL: within ±0.03 of lgAvg
     *   · EASY   : EPA ≥ lgAvg + 0.05   (bottom-8 territory — target the fade)
     *
     * Lower EPA/play allowed = better defense = TOUGHER matchup, hence the
     * ≤ comparison for the TOUGH / BRUTAL buckets.
     */
    private const TAG_BRUTAL_DELTA = -0.08;
    private const TAG_TOUGH_DELTA  = -0.03;
    private const TAG_NEUTRAL_DELTA = 0.03;
    private const TAG_EASY_DELTA   = 0.05;

    /** Pool chunk size — matches NflUsageTrendService; Hostinger PHP-FPM budget. */
    private const POOL_CHUNK = 12;

    /** Source label for the proxy path. Starts with "proxy" so the drawer
     *  suffixes the eyebrow with " · proxy". */
    private const PROXY_LABEL = 'proxy · yards-allowed composite';

    /**
     * NFL team abbreviation → ESPN numeric team id. Mirrored from
     * NflDefenseService to keep the service self-contained.
     */
    private const TEAM_IDS = [
        'ARI' => 22, 'ATL' => 1,  'BAL' => 33, 'BUF' => 2,
        'CAR' => 29, 'CHI' => 3,  'CIN' => 4,  'CLE' => 5,
        'DAL' => 6,  'DEN' => 7,  'DET' => 8,  'GB'  => 9,
        'HOU' => 34, 'IND' => 11, 'JAX' => 30, 'KC'  => 12,
        'LAC' => 24, 'LAR' => 14, 'LV'  => 13, 'MIA' => 15,
        'MIN' => 16, 'NE'  => 17, 'NO'  => 18, 'NYG' => 19,
        'NYJ' => 20, 'PHI' => 21, 'PIT' => 23, 'SEA' => 26,
        'SF'  => 25, 'TB'  => 27, 'TEN' => 10, 'WSH' => 28,
    ];

    /**
     * Fetch a single team's defensive EPA profile vs the given position.
     * Returns null on unknown team / position, upstream failure, or a
     * payload whose shape doesn't let us derive the target team's number.
     *
     * Never throws.
     */
    public function fetch(string $teamCode, string $position): ?NflDefenseEpa
    {
        $code = strtoupper(trim($teamCode));
        $pos  = strtoupper(trim($position));

        if ($code === '' || ! isset(self::TEAM_IDS[$code]) || ! isset(self::POSITION_PHASE[$pos])) {
            return null;
        }

        $phase = self::POSITION_PHASE[$pos];
        $year  = $this->currentYear();
        $key   = CacheSchema::key('nfl.defense.epa.v1', $code, $pos, $year);

        $cached = Cache::get($key);
        if ($cached instanceof NflDefenseEpa) {
            return $cached;
        }
        // Explicit cached-null handling: we store nulls so a confirmed-null
        // team doesn't re-fetch every drawer render.
        if ($cached === null && Cache::has($key)) {
            return null;
        }

        // Cold cache — hit the single byteam payload, which carries every
        // team's number. We cache ALL 32 teams in one pass so sibling
        // positions on the same phase warm for free.
        $this->refreshPhase($phase, $year);

        $cached = Cache::get($key);
        return $cached instanceof NflDefenseEpa ? $cached : null;
    }

    /**
     * Pooled fetch for a whole slate's (team, position) pairs. Buckets by
     * phase, warms each phase in ONE HTTP call (byteam ships all 32 teams
     * per phase), and returns the per-pair results.
     *
     * ESPN's byteam endpoint doesn't need per-pair pooling, but the slate
     * service calls this once per build to pre-warm the cache so individual
     * drawer renders are instant. The POOL_CHUNK knob stays for API
     * uniformity with NflUsageTrendService — effectively a no-op since each
     * phase is a single call.
     *
     * @param  array<int, array{team:string, position:string}>  $teamPositionPairs
     * @return array<string, ?NflDefenseEpa>  keyed "{TEAM}.{POS}"
     */
    public function fetchMany(array $teamPositionPairs): array
    {
        $out = [];
        $year = $this->currentYear();

        // Group pairs by phase so we fetch each phase's byteam payload at
        // most once per slate build. Also stage cache misses so we only
        // refresh the phase when something actually needs it.
        $needPhases = []; // phase => true
        $wanted = [];     // key => [code, pos, phase]

        foreach ($teamPositionPairs as $pair) {
            $code = strtoupper(trim((string) ($pair['team'] ?? '')));
            $pos  = strtoupper(trim((string) ($pair['position'] ?? '')));
            if ($code === '' || ! isset(self::TEAM_IDS[$code]) || ! isset(self::POSITION_PHASE[$pos])) {
                continue;
            }
            $phase = self::POSITION_PHASE[$pos];
            $mapKey = $code.'.'.$pos;

            $cacheKey = CacheSchema::key('nfl.defense.epa.v1', $code, $pos, $year);
            $cached = Cache::get($cacheKey);
            if ($cached instanceof NflDefenseEpa) {
                $out[$mapKey] = $cached;
                continue;
            }
            if ($cached === null && Cache::has($cacheKey)) {
                $out[$mapKey] = null;
                continue;
            }

            $wanted[$mapKey] = [$code, $pos, $phase];
            $needPhases[$phase] = true;
        }

        if ($wanted === []) {
            return $out;
        }

        // Chunk the phase refresh calls so the external signature stays
        // consistent with NflUsageTrendService's pooled fetch; in practice
        // there are at most two phases so one chunk covers everything.
        foreach (array_chunk(array_keys($needPhases), self::POOL_CHUNK) as $phaseChunk) {
            foreach ($phaseChunk as $phase) {
                $this->refreshPhase($phase, $year);
            }
        }

        foreach ($wanted as $mapKey => [$code, $pos, $_phase]) {
            $cacheKey = CacheSchema::key('nfl.defense.epa.v1', $code, $pos, $year);
            $cached = Cache::get($cacheKey);
            $out[$mapKey] = $cached instanceof NflDefenseEpa ? $cached : null;
        }

        return $out;
    }

    /**
     * Hit the byteam defense payload for the given phase, derive every
     * team's EPA proxy relative to the league average, and persist each
     * (team, position) DTO under the shared cache key the single `fetch`
     * path reads from. Known-null entries (teams the payload skipped) also
     * get cached so a serial re-fetch doesn't retry the whole phase.
     */
    private function refreshPhase(string $phase, int $year): void
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::BYTEAM_API, ['category' => 'defense']);
        } catch (Throwable $e) {
            Log::warning('NflDefenseEpaService: HTTP failed', [
                'phase' => $phase,
                'error' => $e->getMessage(),
            ]);
            $this->cacheAllNullForPhase($phase, $year);
            return;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            $this->cacheAllNullForPhase($phase, $year);
            return;
        }

        $body = $response->json();
        if (! is_array($body)) {
            $this->cacheAllNullForPhase($phase, $year);
            return;
        }

        try {
            $perTeam = $this->extractPerTeamYpg($body, $phase);
        } catch (Throwable $e) {
            Log::warning('NflDefenseEpaService: parse failed', [
                'phase' => $phase,
                'error' => $e->getMessage(),
            ]);
            $this->cacheAllNullForPhase($phase, $year);
            return;
        }

        if ($perTeam === []) {
            $this->cacheAllNullForPhase($phase, $year);
            return;
        }

        // League-wide YPG allowed → EPA/play. League avg of the derived EPA
        // is ~0 by construction (centered), but we compute it off the raw
        // ypg so tiny sampling noise shows up as a non-zero avg rather than
        // being forced to 0.
        $lgAvgYpg = array_sum($perTeam) / count($perTeam);
        $playsPerGame = self::PLAYS_PER_GAME[$phase] ?? 30.0;

        $epaByTeam = []; // team_id => epa
        foreach ($perTeam as $tid => $ypg) {
            $epaByTeam[$tid] = (($ypg - $lgAvgYpg) / $playsPerGame) * self::YPP_TO_EPA;
        }

        $lgAvgEpa = array_sum($epaByTeam) / max(1, count($epaByTeam));

        // Rank ASC on EPA: a MORE-negative EPA/play allowed = better defense
        // = rank 1. (Opposite convention to NflDefenseProfile::positionRank
        // where 1 = worst — see the NflDefenseEpa docblock.)
        $sorted = $epaByTeam;
        asort($sorted);
        $rankByTeam = [];
        $i = 0;
        foreach (array_keys($sorted) as $tid) {
            $i++;
            $rankByTeam[$tid] = $i;
        }

        // Persist every team on this phase under each applicable position's
        // cache key. QB / WR / TE share the passing phase, RB owns rushing.
        $positionsForPhase = array_keys(array_filter(
            self::POSITION_PHASE,
            static fn ($p) => $p === $phase,
        ));

        foreach (self::TEAM_IDS as $code => $tid) {
            $epa  = $epaByTeam[$tid] ?? null;
            $rank = $rankByTeam[$tid] ?? null;

            foreach ($positionsForPhase as $pos) {
                $cacheKey = CacheSchema::key('nfl.defense.epa.v1', $code, $pos, $year);
                if ($epa === null || $rank === null) {
                    Cache::put($cacheKey, null, self::CACHE_TTL_SECONDS);
                    continue;
                }

                $tag = $this->difficultyTagFor($epa, $lgAvgEpa);
                $dto = new NflDefenseEpa(
                    epaPerPlayVsPosition: round($epa, 4),
                    epaPerPlayLeagueAvg:  round($lgAvgEpa, 4),
                    leagueRank:           (int) $rank,
                    difficultyTag:        $tag,
                    position:             $pos,
                    sourceLabel:          self::PROXY_LABEL,
                );
                Cache::put($cacheKey, $dto, self::CACHE_TTL_SECONDS);
            }
        }
    }

    /**
     * On full-phase failure, mark every (team, position) under this phase
     * as cached-null for the TTL so we don't hammer the endpoint. A single
     * HTTP outage shouldn't blank the slate every subsequent render.
     */
    private function cacheAllNullForPhase(string $phase, int $year): void
    {
        $positionsForPhase = array_keys(array_filter(
            self::POSITION_PHASE,
            static fn ($p) => $p === $phase,
        ));
        foreach (self::TEAM_IDS as $code => $_tid) {
            foreach ($positionsForPhase as $pos) {
                $cacheKey = CacheSchema::key('nfl.defense.epa.v1', $code, $pos, $year);
                // Short TTL on failure-null so a transient outage recovers
                // within one slate build rather than six hours.
                Cache::put($cacheKey, null, 60 * 5);
            }
        }
    }

    /**
     * Walk the byteam payload and return team_id → opponent yards-per-game
     * for the requested phase. Skips teams whose block doesn't carry a
     * usable number so a partially populated payload still yields a usable
     * league average.
     *
     * @param  array<mixed>  $body
     * @return array<int, float>
     */
    private function extractPerTeamYpg(array $body, string $phase): array
    {
        $teams = data_get($body, 'teams', []);
        if (! is_array($teams) || $teams === []) {
            return [];
        }

        $index = $this->findStatIndex($body, $phase);
        if ($index === null) {
            return [];
        }

        $perTeam = [];
        foreach ($teams as $team) {
            $tid = data_get($team, 'team.id');
            if (! is_numeric($tid)) {
                continue;
            }
            $tid = (int) $tid;

            $block = $this->opponentBlock($team, $phase);
            if ($block === null) {
                continue;
            }
            $val = data_get($block, 'values.'.$index);
            if (! is_numeric($val)) {
                continue;
            }
            $perTeam[$tid] = (float) $val;
        }

        return $perTeam;
    }

    /**
     * Column index for the yards-per-game stat on the phase's top-level
     * category glossary. Tries each alias in order so a schema drift to a
     * sibling column name still resolves. Returns null when no alias
     * matches — the caller then aborts the phase refresh.
     *
     * @param  array<mixed>  $body
     */
    private function findStatIndex(array $body, string $phase): ?int
    {
        $aliases = self::YPG_NAME_ALIASES[$phase] ?? [];
        foreach ((array) data_get($body, 'categories', []) as $cat) {
            if (strtolower((string) data_get($cat, 'name', '')) !== strtolower($phase)) {
                continue;
            }
            $names = array_map('strval', (array) data_get($cat, 'names', []));
            foreach ($aliases as $alias) {
                foreach ($names as $i => $n) {
                    if (strtolower($n) === strtolower($alias)) {
                        return (int) $i;
                    }
                }
            }
        }
        return null;
    }

    /**
     * Locate the "Opponent {Category}" block on a team entry — the defense-
     * allowed numbers. Mirrors the NflMatchupService helper.
     *
     * @return array<mixed>|null
     */
    private function opponentBlock(mixed $team, string $wantedCategory): ?array
    {
        foreach ((array) data_get($team, 'categories', []) as $cat) {
            if (strtolower((string) data_get($cat, 'name', '')) !== strtolower($wantedCategory)) {
                continue;
            }
            $display   = strtolower((string) data_get($cat, 'displayName', ''));
            $isDefense = str_starts_with($display, 'opponent')
                || strtolower((string) data_get($cat, 'type', '')) === 'opponent';
            if ($isDefense) {
                return is_array($cat) ? $cat : null;
            }
        }
        return null;
    }

    /**
     * Difficulty tag from a (team EPA, league avg EPA) pair. See class
     * docblock for the band definitions.
     *
     * Lower EPA/play allowed = better defense = TOUGHER matchup for the
     * offense, so the ≤ comparisons feed the TOUGH / BRUTAL buckets.
     */
    private function difficultyTagFor(float $epa, float $lgAvg): string
    {
        $delta = $epa - $lgAvg;
        if ($delta <= self::TAG_BRUTAL_DELTA) {
            return 'BRUTAL';
        }
        if ($delta <= self::TAG_TOUGH_DELTA) {
            return 'TOUGH';
        }
        if ($delta >= self::TAG_EASY_DELTA) {
            return 'EASY';
        }
        if (abs($delta) <= self::TAG_NEUTRAL_DELTA) {
            return 'NEUTRAL';
        }
        // Between TOUGH and NEUTRAL (delta in (-0.03, +0.03] already covered,
        // so here delta is in (-0.05, -0.03) → still slightly tough-leaning)
        // or between NEUTRAL and EASY (delta in (+0.03, +0.05)) → neutral.
        // Fold ambiguous mid-bands into NEUTRAL so the user never sees a
        // "weak TOUGH" that doesn't match the headline score.
        return 'NEUTRAL';
    }

    /** Current season year — reads the test clock so fakes can freeze it. */
    private function currentYear(): int
    {
        return (int) CarbonImmutable::now()->format('Y');
    }
}
