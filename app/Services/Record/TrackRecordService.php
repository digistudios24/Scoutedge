<?php

declare(strict_types=1);

namespace App\Services\Record;

use App\Models\PickFeature;
use App\Models\RecordDay;
use App\Models\RecordPick;
use App\Services\Learning\PlayerResultsService;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\Picks\SlateParlayBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The public verified track record.
 *
 * Lock: shortly before a game date's first game, the top 8 picks by model
 * chance (what subscribers see first on /pick) and the 3-leg one-per-game
 * parlay are written once, with the lock time and a SHA-256 fingerprint of
 * the canonical pick list. A locked day is never rewritten.
 *
 * Grade: the next morning, each pick becomes hit / miss from the box score,
 * or void when the player did not play. The parlay is a miss when any leg
 * misses, void when a leg did not play and none missed, else a hit.
 */
final class TrackRecordService
{
    public const SPORTS = ['nhl', 'nfl'];

    /** Picks lock this long before the day's first game. */
    public const LOCK_LEAD_MINUTES = 45;

    private const TOP_N = 8;

    private const ID_KEY = ['nhl' => 'nhl_id', 'nfl' => 'espn_id'];

    public function __construct(private readonly PlayerResultsService $results) {}

    /**
     * Lock every game date on the sport's current slate whose first game
     * is within the lead window. Returns the days locked by this call.
     *
     * @return array<int, RecordDay>
     */
    public function lock(string $sport, ?CarbonImmutable $now = null, bool $force = false): array
    {
        $sport = strtolower($sport);
        if (! in_array($sport, self::SPORTS, true)) {
            return [];
        }
        $now ??= CarbonImmutable::now(config('app.timezone'));

        $byDate = [];
        foreach ($this->slate($sport, $now) as $game) {
            $date = (string) ($game['game_date'] ?? '');
            if ($date !== '') {
                $byDate[$date][] = $game;
            }
        }

        $locked = [];
        foreach ($byDate as $date => $games) {
            if (RecordDay::query()->where('sport', $sport)->whereDate('date', $date)->exists()) {
                continue;
            }
            $starts = array_filter(array_map(static fn ($g) => SlateParlayBuilder::startTime($g), $games));
            if ($starts === []) {
                continue;
            }
            $first = min($starts);
            if (! $force && $now->lt($first->subMinutes(self::LOCK_LEAD_MINUTES))) {
                continue;
            }
            // Only games that have not started count; a lock that runs late
            // never takes a pick from a game already under way.
            $open = array_values(array_filter($games, static fn ($g) => ! SlateParlayBuilder::gameStarted($g, $now)));
            if ($open === []) {
                continue;
            }
            $day = $this->write($sport, $date, $open, $first, $now);
            if ($day !== null) {
                $locked[] = $day;
            }
        }

        return $locked;
    }

    /**
     * Grade a locked day from the box scores. False when games are not
     * final yet.
     */
    public function grade(RecordDay $day): bool
    {
        $res = $this->results->forDate($day->sport, $day->date->toDateString());
        if ($res === null) {
            return false;
        }
        $this->applyResults($day, $res);

        return true;
    }

    /**
     * Write box-score results onto a locked day's picks and parlay.
     *
     * @param  array{played: array<int, bool>, hits: array<int, int>}  $res
     */
    public function applyResults(RecordDay $day, array $res): void
    {
        DB::transaction(function () use ($day, $res): void {
            $legs = [];
            foreach ($day->picks as $pick) {
                $id = $pick->player_id;
                $n = (int) ($res['hits'][$id] ?? 0);
                $result = ! isset($res['played'][$id]) ? 'void' : ($n > 0 ? 'hit' : 'miss');
                $pick->update(['result' => $result, 'stat' => $result === 'void' ? null : $n]);
                if ($pick->kind === 'parlay') {
                    $legs[] = $result;
                }
            }
            $parlay = null;
            if ($legs !== []) {
                $parlay = in_array('miss', $legs, true) ? 'miss' : (in_array('void', $legs, true) ? 'void' : 'hit');
            }
            $day->update(['parlay_result' => $parlay, 'graded_at' => now()]);
        });
        \Illuminate\Support\Facades\Cache::forget("v1:record.page.{$day->sport}");
    }

    /**
     * Canonical pick list a day's fingerprint is computed from. Published
     * at /record/{sport}/{date}.json so anyone can recompute the hash.
     */
    public function canonical(RecordDay $day): string
    {
        $picks = $day->picks->map(static fn (RecordPick $p) => [
            'kind'      => $p->kind,
            'rank'      => $p->rank,
            'player_id' => $p->player_id,
            'name'      => $p->name,
            'team'      => $p->team,
            'prob'      => round($p->prob, 4),
        ])->values()->all();

        return self::encode([
            'sport'     => $day->sport,
            'date'      => $day->date->toDateString(),
            'locked_at' => $day->locked_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'picks'     => $picks,
        ]);
    }

    /**
     * Hit rate, model expectation and parlay record over a window.
     *
     * @return array<string, mixed>
     */
    public function stats(string $sport, ?int $days = null): array
    {
        $from = $days !== null ? CarbonImmutable::now(config('app.timezone'))->subDays($days)->toDateString() : null;

        $dayQuery = RecordDay::query()->where('sport', $sport)->whereNotNull('graded_at');
        if ($from !== null) {
            $dayQuery->whereDate('date', '>=', $from);
        }
        $dayIds = $dayQuery->pluck('id');

        $picks = RecordPick::query()->whereIn('record_day_id', $dayIds)->get();
        $top = $picks->where('kind', 'top');
        $graded = $top->whereIn('result', ['hit', 'miss']);

        $tiers = [];
        foreach (['elite', 'target', 'watch'] as $tier) {
            $set = $graded->filter(static fn ($p) => strtolower((string) $p->tier) === $tier);
            if ($set->count() > 0) {
                $tiers[$tier] = $this->summary($set);
            }
        }

        $parlayDays = RecordDay::query()->whereIn('id', $dayIds)->whereIn('parlay_result', ['hit', 'miss'])->pluck('parlay_result', 'id');
        $parlayProb = [];
        foreach ($picks->where('kind', 'parlay')->groupBy('record_day_id') as $dayId => $legs) {
            if (isset($parlayDays[$dayId])) {
                $parlayProb[] = array_product($legs->pluck('prob')->all());
            }
        }

        return [
            'days'     => $dayIds->count(),
            'picks'    => $this->summary($graded),
            'voids'    => $top->where('result', 'void')->count(),
            'tiers'    => $tiers,
            'parlay'   => [
                'n'        => $parlayDays->count(),
                'hits'     => $parlayDays->filter(static fn ($r) => $r === 'hit')->count(),
                'expected' => $parlayProb === [] ? null : array_sum($parlayProb) / count($parlayProb),
            ],
            'baseline' => $this->baseline($sport, $from),
        ];
    }

    /**
     * Locked days, newest first, with their picks.
     *
     * @return Collection<int, RecordDay>
     */
    public function days(string $sport, int $limit = 14): Collection
    {
        return RecordDay::query()
            ->where('sport', $sport)
            ->orderByDesc('date')
            ->limit($limit)
            ->with('picks')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function encode(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  Collection<int, RecordPick>  $set
     * @return array{n: int, hits: int, rate: float|null, expected: float|null}
     */
    private function summary(Collection $set): array
    {
        $n = $set->count();
        $hits = $set->where('result', 'hit')->count();

        return [
            'n'        => $n,
            'hits'     => $hits,
            'rate'     => $n > 0 ? $hits / $n : null,
            'expected' => $n > 0 ? (float) $set->avg('prob') : null,
        ];
    }

    /**
     * Hit rate of every graded player the model scored over the same
     * window: what picking an average slate player would have done.
     */
    private function baseline(string $sport, ?string $from): ?float
    {
        $q = PickFeature::query()->where('sport', $sport)->where('played', true)->whereNotNull('hit');
        if ($from !== null) {
            $q->whereDate('date', '>=', $from);
        }
        $n = (clone $q)->count();
        if ($n < 200) {
            return null;
        }

        return (clone $q)->where('hit', true)->count() / $n;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function slate(string $sport, CarbonImmutable $now): array
    {
        // Read the slate the way /pick does (cache-only, late scratches
        // dropped, insights re-ranked); build it only when the cache is cold.
        $svc = match ($sport) {
            'nhl'   => app(NhlTodaySlateService::class),
            'nfl'   => app(NflTodaySlateService::class),
            default => null,
        };
        if ($svc === null) {
            return [];
        }
        $slate = $svc->peek($now);
        if ($slate === []) {
            $svc->slateFor($now);
            $slate = $svc->peek($now);
        }

        return $slate;
    }

    /**
     * @param  array<int, array<string, mixed>>  $games
     */
    private function write(string $sport, string $date, array $games, CarbonImmutable $first, CarbonImmutable $now): ?RecordDay
    {
        $idKey = self::ID_KEY[$sport];
        $rows = array_merge(...array_values(SlateParlayBuilder::rows($games) ?: [[]]));
        usort($rows, static fn ($a, $b) => ($b['insight']['prob'] ?? 0) <=> ($a['insight']['prob'] ?? 0));

        $top = [];
        $seen = [];
        foreach ($rows as $r) {
            $id = (int) ($r[$idKey] ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $top[] = $r;
            if (count($top) === self::TOP_N) {
                break;
            }
        }
        if ($top === []) {
            return null;
        }

        $parlay = SlateParlayBuilder::parlays(SlateParlayBuilder::pool($games, $now)['games'])[3] ?? null;
        $scoreKey = $sport === 'nhl' ? 'goalScore' : 'tdScore';
        $row = static fn (array $r, string $kind, int $rank) => [
            'kind'      => $kind,
            'rank'      => $rank,
            'player_id' => (int) $r[$idKey],
            'name'      => (string) ($r['name'] ?? ''),
            'team'      => ($r['team'] ?? '') !== '' ? (string) $r['team'] : null,
            'position'  => ($r['position'] ?? '') !== '' ? substr((string) $r['position'], 0, 4) : null,
            'matchup'   => substr(str_replace(' ', '', (string) ($r['_matchup'] ?? '')), 0, 16) ?: null,
            'game_time' => ($r['_gameTime'] ?? '') !== '' ? substr((string) $r['_gameTime'], 0, 16) : null,
            'tier'      => $r[$scoreKey]['tier'] ?? null,
            'prob'      => round((float) ($r['insight']['prob'] ?? 0), 4),
        ];

        $picks = [];
        foreach ($top as $i => $r) {
            $picks[] = $row($r, 'top', $i + 1);
        }
        foreach (($parlay['games'] ?? []) as $i => $g) {
            $picks[] = $row($g['best'], 'parlay', $i + 1);
        }

        return DB::transaction(function () use ($sport, $date, $games, $first, $now, $picks) {
            $day = RecordDay::create([
                'sport'         => $sport,
                'date'          => $date,
                'locked_at'     => $now->startOfSecond(),
                'first_game_at' => $first,
                'games'         => count($games),
                'hash'          => str_repeat('0', 64),
            ]);
            foreach ($picks as $p) {
                $day->picks()->create($p);
            }
            $day->load('picks');
            $day->update(['hash' => hash('sha256', $this->canonical($day))]);
            \Illuminate\Support\Facades\Cache::forget("v1:record.page.{$sport}");

            return $day;
        });
    }
}
