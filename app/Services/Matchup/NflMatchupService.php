<?php

namespace App\Services\Matchup;

use App\Dtos\NflMatchupContext;
use App\Enums\Sport;
use App\Models\Flag;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NflMatchupService — builds a compact matchup context for an NFL flag from
 * ESPN's free public feeds. No auth, no key, best-effort: anything ESPN
 * fails to hand us drops to null on the DTO instead of exploding the form.
 *
 * Design notes:
 *   · ESPN reports team defense in per-game averages; the "yards allowed"
 *     stat and its `rank` field both come from the same team-statistics
 *     payload, so one call gives us both numbers.
 *   · Athlete IDs aren't stored on the roster JSON (public/players/nfl.json
 *     is name/team/pos only), so we resolve them at request time via ESPN's
 *     site search endpoint. The search result is cached alongside the
 *     matchup payload so we don't pay for it on cache-hit reads.
 *   · Snap counts are NOT in ESPN's free feed. The DTO carries the field so
 *     the Blade can render a stub once a snap-count source lands, but the
 *     service leaves it null today rather than fabricating a number.
 *   · Game-script risk is derived from the closing spread on the event:
 *     the player's team a 6+ favorite → 'low' (positive script for their
 *     side of the ball), a 7+ underdog → 'high', anything in between →
 *     'medium'. Null when ESPN doesn't carry odds for the event.
 *   · Cache TTL is 6 hours per (team, opponent, position, athlete, date).
 *     The date component pins the key to today so a Sunday-morning schedule
 *     change (rare) still refreshes overnight.
 */
class NflMatchupService
{
    /** Root of ESPN's public site.api. Never carries auth. */
    private const SITE_API = 'https://site.api.espn.com/apis/site/v2/sports/football/nfl';

    /** Search endpoint (separate host / API family from site.api). */
    private const SEARCH_API = 'https://site.web.api.espn.com/apis/common/v3/search';

    /** Team-stats "byteam" endpoint — carries defense-allowed stats for all
     *  32 teams in one payload, letting us derive rank by sorting locally
     *  without depending on ESPN including a `rank` field. */
    private const BYTEAM_API = 'https://site.web.api.espn.com/apis/common/v3/sports/football/nfl/statistics/byteam';

    /** Athlete gamelog lives on the common/v3 API family (site.api's
     *  legacy /athletes/{id}/gamelog route returns 404 for this shape). */
    private const GAMELOG_API_BASE = 'https://site.web.api.espn.com/apis/common/v3/sports/football/nfl/athletes';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** Cache TTL, seconds (6 hours). */
    private const CACHE_TTL_SECONDS = 21_600;

    /** NFL team abbreviation → ESPN numeric team id. Kept as an internal
     *  constant so the service is self-contained; the roster JSON only
     *  stores abbreviations, and ESPN's endpoints are keyed by numeric id. */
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
     * Per-position lookup shape:
     *   - stat_category : ESPN "byteam" category name to walk into
     *                     ('passing' or 'rushing').
     *   - stat_name     : ESPN stat name inside the "Opponent {Category}"
     *                     block that carries "yards allowed per game".
     *                     We treat WR/TE/QB as "opponent passing yards
     *                     allowed" and RB as rushing — the free feed
     *                     doesn't break defense down by position, so
     *                     this is the best defensible proxy.
     *   - share         : friendly label for `share_trend_l3`
     *   - stat_names    : ordered list of possible column names in the
     *                     athlete gamelog `names` array to pull that
     *                     share from (ESPN uses e.g. "TGTS" or "TAR").
     *   - phase         : 'passing' | 'rushing' — picks the league-avg
     *                     reference number.
     */
    private const POSITION_METRIC = [
        'WR' => [
            'stat_category' => 'passing',
            'stat_name'     => 'passingYardsPerGame',
            'share'         => 'targets',
            'stat_names'    => ['TGTS', 'TAR', 'TGT'],
            'phase'         => 'passing',
        ],
        'TE' => [
            'stat_category' => 'passing',
            'stat_name'     => 'passingYardsPerGame',
            'share'         => 'targets',
            'stat_names'    => ['TGTS', 'TAR', 'TGT'],
            'phase'         => 'passing',
        ],
        'RB' => [
            'stat_category' => 'rushing',
            'stat_name'     => 'rushingYardsPerGame',
            'share'         => 'carries',
            'stat_names'    => ['CAR', 'ATT'],
            'phase'         => 'rushing',
        ],
        'QB' => [
            'stat_category' => 'passing',
            'stat_name'     => 'passingYardsPerGame',
            'share'         => 'attempts',
            'stat_names'    => ['ATT', 'PA'],
            'phase'         => 'passing',
        ],
    ];

    /** League-avg per-game reference. Rough baseline for the "vs X lg avg"
     *  chip in the view; not used for any threshold logic. */
    private const LEAGUE_AVG = [
        'passing' => 225.0,
        'rushing' => 115.0,
    ];

    /** Spread thresholds for game-script risk. See class doc. */
    private const SPREAD_FAVORED_LOW  = 6.0;
    private const SPREAD_UNDERDOG_HIGH = 7.0;

    /**
     * Build a matchup context for the given Flag. Returns null for wrong
     * sport, unknown team/position, or when ESPN's schedule endpoint fails
     * — those are the only cases where the panel can't render anything at
     * all. Partial failures on any downstream call (defense stats, athlete
     * search, gamelog, odds) drop that field to null on the DTO.
     */
    public function forFlag(Flag $flag): ?NflMatchupContext
    {
        $sport = $flag->sport instanceof Sport
            ? $flag->sport
            : Sport::tryFrom((string) $flag->sport);

        if ($sport !== Sport::NFL) {
            return null;
        }

        $team       = strtoupper(trim((string) ($flag->team ?? '')));
        $pos        = strtoupper(trim((string) ($flag->position ?? '')));
        $playerName = trim((string) ($flag->player_name ?? ''));

        if (! isset(self::TEAM_IDS[$team]) || ! isset(self::POSITION_METRIC[$pos]) || $playerName === '') {
            return null;
        }

        $today = CarbonImmutable::now()->format('Y-m-d');
        $key = sprintf(
            'matchup:nfl:%s:%s:%s:%s',
            $team,
            $pos,
            $today,
            substr(md5(strtolower($playerName)), 0, 12),
        );

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($team, $pos, $playerName) {
            return $this->build($team, $pos, $playerName);
        });
    }

    /**
     * Game-script risk from a spread details string ("KC -6.5") given the
     * player's team abbreviation. Exposed publicly for direct testing —
     * the odds string shape is the most ESPN-variable piece of the flow.
     */
    public function deriveGameScriptRisk(?string $oddsDetails, string $playerTeam): ?string
    {
        if ($oddsDetails === null || trim($oddsDetails) === '') {
            return null;
        }

        // Expected shape: "<ABBR> [+-]<number>[.<n>]" — e.g. "KC -6.5" or
        // "DEN +3". Anything that doesn't match yields null so we don't
        // guess-classify on a shape we haven't seen.
        if (! preg_match('/([A-Z]{2,4})\s*([+-]?\d+(?:\.\d+)?)/', strtoupper($oddsDetails), $m)) {
            return null;
        }

        $spreadTeam = $m[1];
        $spreadNum  = (float) $m[2];
        $team       = strtoupper($playerTeam);

        // Convention: "KC -6.5" means Kansas City are 6.5-point favorites.
        // Flip the sign when the spread's listed team isn't the player's
        // team so `$diff` is always "how favored is the player's team".
        $diff = ($spreadTeam === $team) ? -$spreadNum : $spreadNum;
        // After the flip, `$diff` = points the player's team is favored
        // by (negative when they're the dog).

        if ($diff >= self::SPREAD_FAVORED_LOW) {
            return 'low';
        }
        if ($diff <= -self::SPREAD_UNDERDOG_HIGH) {
            return 'high';
        }
        return 'medium';
    }

    // ---- pipeline --------------------------------------------------------

    private function build(string $team, string $pos, string $playerName): ?NflMatchupContext
    {
        $teamId = self::TEAM_IDS[$team];
        $meta   = self::POSITION_METRIC[$pos];

        // 1) Schedule → today's opponent + odds.
        $game = $this->findTodaysGame($teamId, $team);
        if ($game === null) {
            return null;
        }

        // 2) Opponent defensive stats (rank + yards-allowed) — pulled from
        //    the league-wide "byteam" payload so we can derive rank
        //    locally by sorting all 32 teams on the target stat.
        [$yardsAllowed, $rank] = $this->fetchOpponentDefense(
            $game['opp_team_id'],
            $meta['stat_category'],
            $meta['stat_name'],
        );

        // 3) Athlete → gamelog → last-3 share.
        $athleteId  = $this->resolveAthleteId($playerName);
        $shareTrend = $athleteId !== null
            ? $this->fetchAthleteShareTrend($athleteId, $meta['stat_names'])
            : null;

        // 4) Game-script risk from the odds string on the event.
        $risk = $this->deriveGameScriptRisk($game['odds_details'], $team);

        return new NflMatchupContext(
            opponent_team_abbr:            $game['opp_abbr'],
            opponent_def_rank_at_pos:      $rank,
            opponent_yards_allowed_at_pos: $yardsAllowed,
            snap_share_l3:                 null,           // no free-feed source
            share_trend_l3:                $shareTrend,
            share_metric:                  $meta['share'],
            game_script_risk:              $risk,
            league_avg_yards_at_pos:       self::LEAGUE_AVG[$meta['phase']],
        );
    }

    /** Window we treat as "the game we care about" — the upcoming event on
     *  the team's schedule falling within this many hours of "now". 48h
     *  covers the common case where the user opens the flag form on
     *  Saturday for a Sunday game and still finds the right event. */
    private const SCHEDULE_WINDOW_HOURS = 48;

    /**
     * Find the current-window game on the team's schedule. Returns the
     * opponent team id, abbreviation, and the raw odds details string —
     * everything the rest of the pipeline needs.
     *
     * @return array{opp_team_id:int, opp_abbr:string, odds_details:?string}|null
     */
    private function findTodaysGame(int $teamId, string $teamAbbr): ?array
    {
        $body = $this->getJson(self::SITE_API."/teams/{$teamId}/schedule");
        if ($body === null) {
            return null;
        }

        $events = data_get($body, 'events', []);
        if (! is_array($events) || $events === []) {
            return null;
        }

        $now = CarbonImmutable::now();
        // We accept a game that already kicked off in the last few hours
        // (post-game references still make sense while stat-clean-up is
        // ongoing), plus any game within SCHEDULE_WINDOW_HOURS ahead.
        $windowStart = $now->subHours(6);
        $windowEnd   = $now->addHours(self::SCHEDULE_WINDOW_HOURS);

        foreach ($events as $ev) {
            $dateStr = (string) data_get($ev, 'date', '');
            if ($dateStr === '') {
                continue;
            }

            try {
                $when = CarbonImmutable::parse($dateStr);
            } catch (Throwable) {
                continue;
            }

            if ($when->lt($windowStart) || $when->gt($windowEnd)) {
                continue;
            }

            $competitors = data_get($ev, 'competitions.0.competitors', []);
            if (! is_array($competitors)) {
                continue;
            }

            $opponent = null;
            foreach ($competitors as $c) {
                $abbr = strtoupper((string) data_get($c, 'team.abbreviation', ''));
                $id   = data_get($c, 'team.id') ?? data_get($c, 'id');
                if ($abbr === '' || $id === null) {
                    continue;
                }
                if ($abbr !== $teamAbbr) {
                    $opponent = ['id' => (int) $id, 'abbr' => $abbr];
                }
            }

            if ($opponent === null) {
                continue;
            }

            $oddsDetails = data_get($ev, 'competitions.0.odds.0.details');
            $oddsDetails = is_string($oddsDetails) && $oddsDetails !== '' ? $oddsDetails : null;

            return [
                'opp_team_id'  => $opponent['id'],
                'opp_abbr'     => $opponent['abbr'],
                'odds_details' => $oddsDetails,
            ];
        }

        return null;
    }

    /**
     * Pull the opponent's yards-allowed-per-game AND its 1-32 rank among
     * all NFL defenses for the given position group.
     *
     * ESPN's "byteam" endpoint carries all 32 teams in one payload.
     * The stat column layout lives in the top-level `categories[]`
     * glossary (map of category name → ordered `names` array). Each
     * team's per-team `categories[]` array carries positional `values[]`
     * and `ranks[]` aligned to that glossary — the "Opponent {Category}"
     * block holds the defense-allowed numbers.
     *
     * We prefer ESPN's own `ranks[i]` value when present. Otherwise we
     * derive the rank locally by ASC-sorting the value across every team
     * that reported one (1 = fewest yards allowed).
     *
     * A non-2xx / oddly shaped payload yields [null, null] so the calling
     * code can just splat the tuple into the DTO fields.
     *
     * @return array{0: ?float, 1: ?int}
     */
    private function fetchOpponentDefense(int $oppTeamId, string $statCategory, string $statName): array
    {
        $body = $this->getJson(self::BYTEAM_API, ['category' => 'defense']);
        if ($body === null) {
            return [null, null];
        }

        $teams = data_get($body, 'teams', []);
        if (! is_array($teams) || $teams === []) {
            return [null, null];
        }

        // Column position for the target stat, read from the top-level
        // glossary. The per-team `names` array is intentionally empty on
        // this endpoint — the schema is only published once per response.
        $index = $this->byteamStatIndex($body, $statCategory, $statName);
        if ($index === null) {
            return [null, null];
        }

        // Collect each team's per-game defense number for the stat.
        // Skip teams where the value is missing rather than treat it as
        // zero — that would poison the ASC-sort rank fallback.
        $values = [];      // team_id => float
        $espnRanks = [];   // team_id => int  (when ESPN carries a rank at that index)

        foreach ($teams as $team) {
            $tid = data_get($team, 'team.id');
            if (! is_numeric($tid)) {
                continue;
            }
            $tid = (int) $tid;

            $block = $this->opponentBlock($team, $statCategory);
            if ($block === null) {
                continue;
            }

            $val = data_get($block, 'values.'.$index);
            if (! is_numeric($val)) {
                continue;
            }
            $values[$tid] = (float) $val;

            $rankVal = data_get($block, 'ranks.'.$index);
            if (is_numeric($rankVal) && (int) $rankVal > 0) {
                $espnRanks[$tid] = (int) $rankVal;
            }
        }

        $oppValue = $values[$oppTeamId] ?? null;
        if ($oppValue === null) {
            return [null, null];
        }

        // Prefer ESPN's own rank when it carries one; otherwise fall back
        // to a local ASC sort so the field is always populated when we
        // have the yards number for every team.
        $rank = $espnRanks[$oppTeamId] ?? null;
        if ($rank === null && $values !== []) {
            asort($values);
            $i = 0;
            foreach (array_keys($values) as $tid) {
                $i++;
                if ($tid === $oppTeamId) {
                    $rank = $i;
                    break;
                }
            }
        }

        return [$oppValue, $rank];
    }

    /**
     * Return the column index of `$statName` inside `$statCategory` on
     * the top-level glossary. Null when either the category or the stat
     * name is missing — either shape means we can't safely index into
     * per-team `values` arrays and should abort the fetch.
     *
     * @param  array<mixed>  $body  decoded byteam response
     */
    private function byteamStatIndex(array $body, string $statCategory, string $statName): ?int
    {
        foreach ((array) data_get($body, 'categories', []) as $cat) {
            if (strtolower((string) data_get($cat, 'name', '')) !== strtolower($statCategory)) {
                continue;
            }
            $names = (array) data_get($cat, 'names', []);
            foreach ($names as $i => $n) {
                if (strtolower((string) $n) === strtolower($statName)) {
                    return (int) $i;
                }
            }
        }
        return null;
    }

    /**
     * Locate a team's "Opponent {Category}" block (the defense-allowed
     * numbers). Returns null when the team has no defense block for the
     * category yet — a Week-1 team that hasn't played, or a bye-week
     * team the endpoint has zeroed out.
     *
     * @return array<mixed>|null
     */
    private function opponentBlock(mixed $team, string $wantedCategory): ?array
    {
        foreach ((array) data_get($team, 'categories', []) as $cat) {
            if (strtolower((string) data_get($cat, 'name', '')) !== strtolower($wantedCategory)) {
                continue;
            }
            $display = strtolower((string) data_get($cat, 'displayName', ''));
            // Defense block's displayName is prefixed "Opponent " — e.g.
            // "Opponent Passing". Some payloads may instead ship a `type`
            // key set to "opponent"; we accept either.
            $isDefense = str_starts_with($display, 'opponent')
                || strtolower((string) data_get($cat, 'type', '')) === 'opponent';
            if ($isDefense) {
                return is_array($cat) ? $cat : null;
            }
        }
        return null;
    }

    /**
     * Best-effort ESPN athlete-id lookup by full name. Returns the first
     * result whose sport / league is NFL. Any failure or empty result →
     * null; the pipeline degrades to "no share trend" in that case.
     *
     * ESPN ships two shapes for this response: a legacy `results[]` array
     * grouped by content type (each with a `contents[]` list), and a
     * newer flat `items[]` list. We accept either and merge into one
     * candidate stream.
     */
    private function resolveAthleteId(string $playerName): ?int
    {
        $body = $this->getJson(self::SEARCH_API, [
            'query' => $playerName,
            'limit' => 5,
            'type'  => 'player',
        ]);
        if ($body === null) {
            return null;
        }

        $candidates = [];

        // Legacy grouped shape.
        foreach ((array) data_get($body, 'results', []) as $group) {
            foreach ((array) data_get($group, 'contents', []) as $item) {
                $candidates[] = $item;
            }
        }
        // Flat items shape.
        foreach ((array) data_get($body, 'items', []) as $item) {
            $candidates[] = $item;
        }

        foreach ($candidates as $item) {
            $league = strtolower((string) (data_get($item, 'league') ?? data_get($item, 'defaultLeagueSlug') ?? ''));
            $sport  = strtolower((string) data_get($item, 'sport', ''));
            $type   = strtolower((string) data_get($item, 'type', ''));

            // NFL results carry either sport=nfl, sport=football+league=nfl,
            // or an nfl league relationship. Accept any of those. A bare
            // sport="football" without league info is ambiguous (could be
            // college football) — we skip it to avoid a wrong-league id.
            $isNfl = $league === 'nfl'
                || ($sport === 'football' && $league === 'nfl')
                || $sport === 'nfl';
            if (! $isNfl) {
                continue;
            }
            // Only real player results — the search endpoint also returns
            // teams and articles alongside players.
            if ($type !== '' && $type !== 'player' && $type !== 'athlete') {
                continue;
            }

            $id = data_get($item, 'id') ?? data_get($item, 'uid');
            if (is_numeric($id)) {
                return (int) $id;
            }
            if (is_string($id) && preg_match('/(\d+)$/', $id, $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /**
     * Last-3-game share trend (targets/carries/attempts) from an athlete
     * gamelog. Oldest → newest so the Blade component can render three
     * left-to-right bars.
     *
     * @param  array<int, string>  $statNames  candidate column names in
     *                                         the `names` header array
     * @return array<int, int>|null
     */
    private function fetchAthleteShareTrend(int $athleteId, array $statNames): ?array
    {
        $body = $this->getJson(self::GAMELOG_API_BASE."/{$athleteId}/gamelog");
        if ($body === null) {
            return null;
        }

        // Column-index lookup: the gamelog carries TWO parallel column
        // headers — `labels` (short codes: REC, TGTS, CAR, ATT) and
        // `names` (full field names: receptions, receivingTargets,
        // rushingAttempts, passingAttempts). Our POSITION_METRIC entries
        // list the short codes; we match against BOTH so an ESPN payload
        // that drops one array or the other still resolves. Categories
        // occasionally shadow the top-level header, so fall back there
        // when neither top-level array carries anything.
        $labels = array_map(
            fn ($n) => strtoupper((string) $n),
            (array) data_get($body, 'labels', []),
        );
        $names = array_map(
            fn ($n) => strtoupper((string) $n),
            (array) data_get($body, 'names', []),
        );
        if ($labels === [] && $names === []) {
            $labels = array_map(
                fn ($n) => strtoupper((string) $n),
                (array) data_get($body, 'seasonTypes.0.categories.0.labels', []),
            );
            $names = array_map(
                fn ($n) => strtoupper((string) $n),
                (array) data_get($body, 'seasonTypes.0.categories.0.names', []),
            );
        }

        // Longhand fallback synonyms — the labels header is short codes,
        // but names uses camelCase field ids; keep both universes so a
        // caller supplying either alone still lands the column.
        $longhand = [
            'TGTS' => 'RECEIVINGTARGETS',
            'TAR'  => 'RECEIVINGTARGETS',
            'TGT'  => 'RECEIVINGTARGETS',
            'CAR'  => 'RUSHINGATTEMPTS',
            'ATT'  => 'PASSINGATTEMPTS',
            'PA'   => 'PASSINGATTEMPTS',
        ];

        $index = null;
        foreach ($statNames as $wanted) {
            $key = strtoupper($wanted);

            // Try short-code position on labels first (production ESPN),
            // then on names (some payloads only publish one header —
            // often our test fixtures name it `names`).
            foreach ([$labels, $names] as $header) {
                $hit = array_search($key, $header, true);
                if ($hit !== false) {
                    $index = (int) $hit;
                    break 2;
                }
            }

            // Longhand camelCase fallback for payloads whose `names`
            // header uses full field ids (e.g. "receivingTargets").
            $long = $longhand[$key] ?? null;
            if ($long !== null) {
                $hit = array_search($long, $names, true);
                if ($hit !== false) {
                    $index = (int) $hit;
                    break;
                }
            }
        }
        if ($index === null) {
            return null;
        }

        // Games are grouped by season type / category. Flatten in encounter
        // order — the gamelog is chronological within each category, so we
        // take the last 3 rows across the flattened list.
        $rows = [];
        foreach ((array) data_get($body, 'seasonTypes', []) as $st) {
            foreach ((array) data_get($st, 'categories', []) as $cat) {
                foreach ((array) data_get($cat, 'events', []) as $ev) {
                    $stats = data_get($ev, 'stats');
                    if (is_array($stats) && isset($stats[$index]) && is_numeric($stats[$index])) {
                        $rows[] = (int) round((float) $stats[$index]);
                    }
                }
            }
        }

        if (count($rows) < 1) {
            return null;
        }

        // Take up to 3 most recent; if fewer, pad the head with the first
        // value so the view always has 3 points to draw (avoids a jagged
        // half-empty bar row on a Week-1 or newly-called-up player).
        $tail = array_slice($rows, -3);
        while (count($tail) < 3) {
            array_unshift($tail, $tail[0]);
        }

        return array_values($tail);
    }

    // ---- HTTP plumbing ---------------------------------------------------

    /**
     * Shared GET → decoded array | null. Any error (throw, non-2xx,
     * non-JSON body) collapses to null and logs a warning — the calling
     * code is written to survive nulls.
     *
     * @param  array<string, mixed>  $query
     * @return array<mixed>|null
     */
    private function getJson(string $url, array $query = []): ?array
    {
        try {
            /** @var Response $resp */
            $resp = $this->http()->get($url, $query);
        } catch (Throwable $e) {
            Log::warning('NflMatchupService: HTTP request failed', [
                'url'   => $url,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if (! $resp->successful()) {
            Log::warning('NflMatchupService: non-2xx response', [
                'url'    => $url,
                'status' => $resp->status(),
            ]);
            return null;
        }

        $body = $resp->json();

        return is_array($body) ? $body : null;
    }

    private function http(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT_SECONDS)->acceptJson();
    }
}
