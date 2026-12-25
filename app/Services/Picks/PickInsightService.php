<?php

declare(strict_types=1);

namespace App\Services\Picks;

use App\Models\PickFeature;
use App\Services\Learning\LearnedWeights;
use App\Models\SlateSnapshot;
use App\Support\MoneylineMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns a scored NHL / NFL slate into something you can pick from in ten
 * seconds. Stamps an `insight` block on every player row:
 *
 *   prob        calibrated chance to score (0-1)
 *   fair        fair American odds at that probability
 *   dots        1-5, how many independent signals agree
 *   risk        SAFE (role / volume driven) or SWING (matchup driven)
 *   verdict     one sentence built from the strongest reasons
 *   chips       up to four short tags (PP1, WEAK G, BELL COW, WIND...)
 *   label       LOCK / CHALK / DARK HORSE on at most one row each
 *
 * Probability comes from the score through a per-sport calibration
 * curve: graded slate_snapshots in 10-point score bins, shrunk toward
 * the MoneylineMath prior (so thin bins don't swing wildly) and forced
 * monotonic so a higher score never shows a lower chance.
 *
 * Reads only. Fail-soft: any error leaves the slate untouched.
 */
final class PickInsightService
{
    /** Graded full-slate rows needed before the curve switches to them. */
    private const MIN_FULL_SLATE = 300;

    private const SCORE_KEY = ['nhl' => 'goalScore', 'nfl' => 'tdScore'];

    /** Prior weight per bin, in pseudo-picks. */
    private const SHRINK = 15;

    /** Graded picks needed before the curve is called "calibrated". */
    private const MIN_CALIBRATED = 30;

    private const LOOKBACK_DAYS = 180;

    /** Below this chance a volume-driven pick still reads as a swing. */
    private const SAFE_FLOOR = ['nhl' => 0.28, 'nfl' => 0.40];

    /**
     * @param  array<int, array<string, mixed>>  $slate
     */
    public function apply(array &$slate, string $sport): void
    {
        $sport = strtolower($sport);
        $scoreKey = self::SCORE_KEY[$sport] ?? null;
        if ($scoreKey === null) {
            return;
        }

        try {
            $curve = $this->curve($sport);
            $ranked = [];

            foreach ($slate as $gi => $game) {
                foreach ($game['players'] ?? [] as $pi => $p) {
                    $score = $p[$scoreKey]['score'] ?? null;
                    if (! is_numeric($score)) {
                        continue;
                    }
                    $insight = $this->insightFor($sport, $p, $scoreKey, (int) $score, $curve);
                    $slate[$gi]['players'][$pi]['insight'] = $insight;
                    $ranked[] = [
                        'gi' => $gi, 'pi' => $pi,
                        'id' => (int) ($p['nhl_id'] ?? $p['espn_id'] ?? 0),
                        'prob' => $insight['prob'], 'dots' => $insight['dots'], 'risk' => $insight['risk'],
                    ];
                }
            }

            $this->assignLabels($slate, $ranked);
            $this->assignLegs($slate);
        } catch (Throwable $e) {
            Log::warning('PickInsightService::apply fail-soft', ['sport' => $sport, 'error' => $e->getMessage()]);
        }
    }

    /**
     * How good a player is as ONE leg of a parlay. A parlay dies on its
     * weakest leg, so raw chance is tilted toward agreement (dots) and
     * volume-driven (SAFE) picks over matchup-dependent ones.
     *
     * @param  array<string, mixed>  $p
     */
    public static function legValue(array $p): float
    {
        $in = $p['insight'] ?? null;
        if (! is_array($in)) {
            return 0.0;
        }
        return (float) $in['prob']
            * (1 + 0.04 * ((int) $in['dots'] - 3))
            * (($in['risk'] ?? '') === 'SAFE' ? 1.05 : 1.0);
    }

    /**
     * Stamp insight.leg = BEST / ALT on the top two parlay legs of each
     * game, for the one-leg-per-game parlay workflow.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function assignLegs(array &$slate): void
    {
        foreach ($slate as $gi => $game) {
            $cands = [];
            foreach ($game['players'] ?? [] as $pi => $p) {
                if (is_array($p['insight'] ?? null)) {
                    $cands[] = [$pi, self::legValue($p)];
                }
            }
            usort($cands, static fn ($a, $b) => $b[1] <=> $a[1]);
            foreach (array_slice($cands, 0, 2) as $rank => [$pi]) {
                $slate[$gi]['players'][$pi]['insight']['leg'] = $rank === 0 ? 'BEST' : 'ALT';
            }
        }
    }

    /**
     * Graded record by tier over the lookback window, for the slate
     * banner. Tiers with fewer than 5 graded picks are omitted.
     *
     * @return array<string, array{hits:int, samples:int, rate:float}>
     */
    public function tierRecord(string $sport, int $days = 90): array
    {
        $sport = strtolower($sport);
        try {
            return Cache::remember("v1:picks.tier_record.{$sport}.{$days}", 600, function () use ($sport, $days) {
                $from = CarbonImmutable::now(config('app.timezone'))->subDays($days)->toDateString();
                $rows = SlateSnapshot::query()
                    ->where('sport', $sport)
                    ->whereNotNull('hit')
                    ->where('date', '>=', $from)
                    ->get(['tier', 'hit']);

                $out = [];
                foreach (['elite', 'target', 'watch'] as $tier) {
                    $set = $rows->filter(fn ($r) => strtolower((string) $r->tier) === $tier);
                    $n = $set->count();
                    if ($n < 5) {
                        continue;
                    }
                    $hits = $set->where('hit', true)->count();
                    $out[$tier] = ['hits' => $hits, 'samples' => $n, 'rate' => $hits / $n];
                }
                return $out;
            });
        } catch (Throwable $e) {
            Log::warning('PickInsightService::tierRecord fail-soft', ['sport' => $sport, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * @return array{points: array<int, float>, samples: int, calibrated: bool}
     */
    public function curve(string $sport): array
    {
        return Cache::remember("v1:picks.curve.{$sport}", 3600, function () use ($sport) {
            $bins = array_fill(0, 10, ['n' => 0, 'hits' => 0]);
            $samples = 0;
            try {
                $from = CarbonImmutable::now(config('app.timezone'))->subDays(self::LOOKBACK_DAYS)->toDateString();
                // Prefer the full-slate log (every scored player, scratches
                // excluded) once it has enough games; slate_snapshots only
                // holds each night's top 8, which skews the curve.
                $rows = PickFeature::query()
                    ->where('sport', $sport)
                    ->where('played', true)
                    ->whereNotNull('hit')
                    ->where('date', '>=', $from)
                    ->get(['score', 'hit']);
                if ($rows->count() < self::MIN_FULL_SLATE) {
                    $rows = SlateSnapshot::query()
                        ->where('sport', $sport)
                        ->whereNotNull('hit')
                        ->whereNotNull('score')
                        ->where('date', '>=', $from)
                        ->get(['score', 'hit']);
                }
                foreach ($rows as $r) {
                    $b = min(9, max(0, intdiv((int) $r->score, 10)));
                    $bins[$b]['n']++;
                    $bins[$b]['hits'] += $r->hit ? 1 : 0;
                    $samples++;
                }
            } catch (Throwable $e) {
                Log::info('PickInsightService: curve query failed, using prior', ['error' => $e->getMessage()]);
            }

            $points = [];
            foreach ($bins as $i => $bin) {
                $prior = $this->prior($sport, $i * 10 + 5);
                $points[$i] = ($bin['hits'] + self::SHRINK * $prior) / ($bin['n'] + self::SHRINK);
            }

            return [
                'points'     => $this->monotone($points, array_map(fn ($b) => $b['n'] + self::SHRINK, $bins)),
                'samples'    => $samples,
                'calibrated' => $samples >= self::MIN_CALIBRATED,
            ];
        });
    }

    /**
     * @param  array{points: array<int, float>}  $curve
     */
    public function probabilityFromCurve(array $curve, int $score): float
    {
        $pts = $curve['points'];
        $x = max(5.0, min(95.0, (float) $score));
        $lo = (int) floor(($x - 5) / 10);
        $hi = min(9, $lo + 1);
        $t = ($x - ($lo * 10 + 5)) / 10;
        return round($pts[$lo] + ($pts[$hi] - $pts[$lo]) * $t, 4);
    }

    private function prior(string $sport, int $score): float
    {
        return $sport === 'nfl'
            ? MoneylineMath::nflTdProbability($score)
            : MoneylineMath::nhlGoalProbability($score);
    }

    /**
     * Weighted pool-adjacent-violators: the smallest change that makes
     * the curve non-decreasing.
     *
     * @param  array<int, float>  $y
     * @param  array<int, float|int>  $w
     * @return array<int, float>
     */
    private function monotone(array $y, array $w): array
    {
        $blocks = [];
        foreach ($y as $i => $v) {
            $blocks[] = ['v' => $v, 'w' => (float) $w[$i], 'n' => 1];
            while (count($blocks) > 1) {
                $b = array_pop($blocks);
                $a = array_pop($blocks);
                if ($a['v'] <= $b['v']) {
                    array_push($blocks, $a, $b);
                    break;
                }
                $wt = $a['w'] + $b['w'];
                $blocks[] = ['v' => ($a['v'] * $a['w'] + $b['v'] * $b['w']) / $wt, 'w' => $wt, 'n' => $a['n'] + $b['n']];
            }
        }
        $out = [];
        foreach ($blocks as $b) {
            for ($k = 0; $k < $b['n']; $k++) {
                $out[] = $b['v'];
            }
        }
        return $out;
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array{points: array<int, float>, samples: int, calibrated: bool}  $curve
     * @return array<string, mixed>
     */
    private function insightFor(string $sport, array $p, string $scoreKey, int $score, array $curve): array
    {
        $rows = array_values(array_filter(
            is_array($p[$scoreKey]['breakdown'] ?? null) ? $p[$scoreKey]['breakdown'] : [],
            static fn ($r) => is_array($r) && isset($r['key']) && ! in_array($r['key'], ['base', 'cap'], true),
        ));

        $prob = $this->probabilityFromCurve($curve, $score);

        $strong = count(array_filter($rows, static fn ($r) => (float) $r['delta'] >= 3 && $r['key'] !== 'home'));
        $against = count(array_filter($rows, static fn ($r) => (float) $r['delta'] <= -3));
        $dots = max(1, min(5, $strong - $against));

        $roleUp = 0.0;
        $otherUp = 0.0;
        foreach ($rows as $r) {
            $d = (float) $r['delta'];
            if ($d <= 0) {
                continue;
            }
            if (($r['kind'] ?? '') === 'role') {
                $roleUp += $d;
            } else {
                $otherUp += $d;
            }
        }
        $isDefenseman = $sport === 'nhl' && strtoupper((string) ($p['position'] ?? '')) === 'D';
        $safe = ! $isDefenseman && $roleUp >= $otherUp && $prob >= self::SAFE_FLOOR[$sport];

        return [
            'prob'        => $prob,
            'fair'        => MoneylineMath::probabilityToAmericanOdds($prob),
            'calibrated'  => $curve['calibrated'],
            'calib_n'     => $curve['samples'],
            'learned_n'   => LearnedWeights::model($sport)['samples'] ?? null,
            'dots'        => $dots,
            'risk'        => $safe ? 'SAFE' : 'SWING',
            'risk_why'    => $safe ? 'Driven by his own role and volume' : ($isDefenseman ? 'Defensemen score rarely, even in good spots' : 'Driven by tonight\'s matchup more than his role'),
            'verdict'     => $this->verdict($sport, $p, $rows),
            'chips'       => $this->chips($sport, $p, $rows),
            'label'       => null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $slate
     * @param  array<int, array{gi:int, pi:int, id:int, prob:float, dots:int, risk:string}>  $ranked
     */
    private function assignLabels(array &$slate, array $ranked): void
    {
        usort($ranked, static fn ($a, $b) => [$b['prob'], $b['dots']] <=> [$a['prob'], $a['dots']]);

        $seen = [];
        $unique = [];
        foreach ($ranked as $r) {
            if ($r['id'] > 0 && isset($seen[$r['id']])) {
                continue;
            }
            $seen[$r['id']] = true;
            $unique[] = $r;
        }
        if ($unique === []) {
            return;
        }

        $taken = [];
        $pick = static function (callable $filter) use ($unique, &$taken): ?array {
            foreach ($unique as $i => $r) {
                if (! isset($taken[$i]) && $filter($r, $i)) {
                    $taken[$i] = true;
                    return $r;
                }
            }
            return null;
        };

        $lock = $pick(static fn ($r) => $r['dots'] >= 4 && $r['risk'] === 'SAFE')
            ?? $pick(static fn ($r) => $r['dots'] >= 4);
        $chalk = $pick(static fn () => true);

        // Dark horse: outside the top 8 by chance, but the most signals
        // agree on him. Sorted by agreement first, then chance.
        $byDots = $unique;
        uasort($byDots, static fn ($a, $b) => [$b['dots'], $b['prob']] <=> [$a['dots'], $a['prob']]);
        $dark = null;
        foreach ($byDots as $i => $r) {
            if ($i >= 8 && ! isset($taken[$i]) && $r['dots'] >= 3) {
                $dark = $r;
                break;
            }
        }

        foreach (['LOCK' => $lock, 'CHALK' => $chalk, 'DARK HORSE' => $dark] as $label => $r) {
            if ($r !== null) {
                $slate[$r['gi']]['players'][$r['pi']]['insight']['label'] = $label;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function verdict(string $sport, array $p, array $rows): ?string
    {
        $pos = array_values(array_filter($rows, static fn ($r) => (float) $r['delta'] > 0 && $r['key'] !== 'home'));
        usort($pos, static fn ($a, $b) => (float) $b['delta'] <=> (float) $a['delta']);
        $neg = array_values(array_filter($rows, static fn ($r) => (float) $r['delta'] <= -3));
        usort($neg, static fn ($a, $b) => (float) $a['delta'] <=> (float) $b['delta']);

        $parts = [];
        $usedKeys = [];
        foreach ($pos as $r) {
            $phrase = $this->phrase($sport, $p, $r, true);
            if ($phrase !== null && ! isset($usedKeys[$r['key']])) {
                $parts[] = $phrase;
                $usedKeys[$r['key']] = true;
            }
            if (count($parts) === 2) {
                break;
            }
        }
        if ($parts === []) {
            return null;
        }

        $sentence = implode(', ', $parts);
        foreach ($neg as $r) {
            $phrase = $this->phrase($sport, $p, $r, false);
            if ($phrase !== null) {
                $sentence .= ', but '.$phrase;
                break;
            }
        }

        return ucfirst($sentence).'.';
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<string, mixed>  $r
     */
    private function phrase(string $sport, array $p, array $r, bool $positive): ?string
    {
        $d = (string) ($r['detail'] ?? '');
        $pos = strtoupper((string) ($p['position'] ?? ''));

        if ($sport === 'nhl') {
            $goalie = str_contains($d, ' · ') ? explode(' · ', $d)[0] : 'the opposing goalie';
            return $positive ? match ($r['key']) {
                'shots'      => 'fires '.strtok($d, ' ').' shots a game',
                'hd'         => 'lives in the slot ('.$d.')',
                'ixg'        => 'top chance quality ('.$d.')',
                'goals'      => 'scoring at '.$d,
                'pp'         => str_contains($d, 'promoted') ? 'just promoted to the top power play'
                                  : (str_starts_with($d, 'PP1') ? 'runs the top power play' : 'gets second-unit PP time'),
                'toi_trend'  => 'his minutes are up ('.$d.')',
                'chance_trend' => 'getting more chances lately ('.$d.')',
                'goalie_form'  => 'faces '.$goalie.', who is slumping',
                'pp_chances' => 'opponent takes a lot of penalties',
                'pk_quality' => 'faces a leaky penalty kill',
                'ozs'        => 'deployed for offense ('.$d.')',
                'goalie'     => 'faces '.$goalie.', who is giving up goals',
                'goalie_zone'=> 'goalie struggles on close shots',
                'goalie_b2b' => 'opposing goalie is on a back-to-back',
                'opp_def'    => 'opponent bleeds scoring chances',
                'pace'       => 'fast-paced matchup',
                'implied'    => 'team implied for '.$d,
                'form'       => 'hot ('.$d.')',
                'finish_due' => 'shooting below his chances and due',
                'chemistry'  => 'his line is clicking',
                default      => null,
            } : match ($r['key']) {
                'finish_hot' => 'finishing well above his chances (regression risk)',
                'skater_b2b' => 'his team played last night',
                'goalie'     => $goalie.' has been stopping everything',
                'opp_def'    => 'the opponent suppresses chances',
                'shots'      => 'shot volume is light',
                'ixg'        => 'chance quality is low',
                'ozs'        => 'he is deployed defensively',
                'implied'    => 'the team total is low',
                'chemistry'  => 'his line has gone cold',
                'pk_quality' => 'the opposing PK is strong',
                'injury_dtd' => 'he is listed day-to-day',
                'toi_trend'  => 'his minutes are down ('.$d.')',
                'chance_trend' => 'his chances have dried up ('.$d.')',
                'goalie_form'  => $goalie.' is on a heater',
                'pp'         => 'he lost his top power-play spot',
                default      => null,
            };
        }

        return $positive ? match ($r['key']) {
            'vacated'      => 'opportunity up: '.$d,
            'role'         => $pos === 'RB' ? 'bell-cow workload ('.$d.')' : 'a top target in this offense ('.$d.')',
            'rb_targets'   => 'involved in the passing game',
            'adot'         => 'gets downfield looks ('.$d.')',
            'trend'        => 'role is rising ('.$d.')',
            'redzone'      => 'real red-zone role ('.implode(', ', array_slice(explode(' · ', $d), 0, 2)).')',
            'def_rank'     => 'soft matchup ('.$d.')',
            'epa'          => 'defense is leaking EPA to his position',
            'rush_matchup' => 'the run game has the edge',
            'implied'      => 'team implied for '.$d,
            'spread'       => str_contains((string) $r['label'], 'Favored') ? 'positive game script as a favorite' : 'should be throwing late as an underdog',
            'script'       => 'favorable game script',
            'pace'         => 'up-tempo game',
            'form'         => (float) $r['delta'] >= 8 ? 'hot ('.$d.')' : 'scored recently ('.$d.')',
            'secondary'    => 'the secondary is banged up ('.$d.')',
            'wind'         => 'wind keeps it on the ground',
            default        => null,
        } : match ($r['key']) {
            'wind'         => 'wind is a concern ('.$d.')',
            'precip'       => 'rain is in the forecast',
            'trend'        => 'his role is shrinking',
            'role'         => 'his role is limited',
            'def_rank'     => 'the defense is tough ('.$d.')',
            'epa'          => 'the defense is stingy',
            'rush_matchup' => 'the run-game matchup is tough',
            'implied'      => 'the team total is low',
            'injury_q'     => 'he is listed questionable',
            'form'         => 'he has gone cold',
            'adot'         => 'he plays an underneath role',
            'redzone'      => 'he barely sees the ball in the red zone',
            'pace'         => 'it projects as a slow game',
            default        => null,
        };
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array{label:string, tone:string}>
     */
    private function chips(string $sport, array $p, array $rows): array
    {
        $pos = strtoupper((string) ($p['position'] ?? ''));
        $candidates = [];
        foreach ($rows as $r) {
            $d = (float) $r['delta'];
            $good = $d >= 2;
            $bad = $d <= -3;
            if (! $good && ! $bad) {
                continue;
            }
            $label = $sport === 'nhl'
                ? match (true) {
                    $r['key'] === 'pp' && $good                   => str_starts_with((string) $r['detail'], 'PP1') ? 'PP1' : null,
                    $r['key'] === 'hd' && $good                   => 'SLOT',
                    $r['key'] === 'ixg' && $good                  => 'HIGH xG',
                    $r['key'] === 'goalie' && $good               => 'WEAK G',
                    $r['key'] === 'goalie' && $bad                => 'HOT G',
                    $r['key'] === 'goalie_b2b'                    => 'G B2B',
                    $r['key'] === 'form' && $good                 => 'HOT',
                    $r['key'] === 'finish_due'                    => 'DUE',
                    $r['key'] === 'finish_hot'                    => 'REGRESS',
                    $r['key'] === 'implied' && $good              => 'HIGH TOTAL',
                    $r['key'] === 'pk_quality' && $good           => 'LEAKY PK',
                    $r['key'] === 'opp_def' && $good              => 'SOFT D',
                    $r['key'] === 'skater_b2b'                    => 'B2B',
                    $r['key'] === 'injury_dtd'                    => 'DTD',
                    $r['key'] === 'toi_trend' && $good            => 'ROLE UP',
                    $r['key'] === 'chance_trend' && $good         => 'CHANCES UP',
                    $r['key'] === 'chance_trend' && $bad          => 'CHANCES DOWN',
                    $r['key'] === 'goalie_form' && $good          => 'G SLUMP',
                    $r['key'] === 'goalie_form' && $bad           => 'G HEATER',
                    $r['key'] === 'toi_trend' && $bad             => 'ROLE DOWN',
                    $r['key'] === 'pp' && $bad                    => 'OFF PP1',
                    default                                       => null,
                }
                : match (true) {
                    $r['key'] === 'vacated' && $good              => 'OPP UP',
                    $r['key'] === 'role' && $good                 => $pos === 'RB' ? 'BELL COW' : 'ALPHA',
                    $r['key'] === 'role' && $bad                  => 'LOW ROLE',
                    $r['key'] === 'trend' && $good                => 'ROLE UP',
                    $r['key'] === 'trend' && $bad                 => 'ROLE DOWN',
                    $r['key'] === 'redzone' && $good && $pos === 'RB' && $d >= 9 => 'GOAL LINE',
                    $r['key'] === 'redzone' && $good              => 'RZ ROLE',
                    $r['key'] === 'redzone' && $bad               => 'NO RZ',
                    $r['key'] === 'def_rank' && $good             => 'SOFT D',
                    $r['key'] === 'def_rank' && $bad              => 'TOUGH D',
                    $r['key'] === 'implied' && $good              => $d >= 6 ? 'SHOOTOUT' : 'HIGH TOTAL',
                    $r['key'] === 'implied' && $bad               => 'LOW TOTAL',
                    $r['key'] === 'secondary' && $good            => 'DB OUT',
                    $r['key'] === 'rush_matchup' && $good         => 'RUN EDGE',
                    $r['key'] === 'wind' && $bad                  => 'WIND',
                    $r['key'] === 'injury_q'                      => 'Q',
                    $r['key'] === 'form' && $d >= 8               => 'HOT',
                    default                                       => null,
                };
            if ($label !== null) {
                $candidates[$label] = ['label' => $label, 'tone' => $good ? 'good' : 'bad', 'w' => abs($d)];
            }
        }

        usort($candidates, static fn ($a, $b) => $b['w'] <=> $a['w']);
        return array_map(static fn ($c) => ['label' => $c['label'], 'tone' => $c['tone']], array_slice($candidates, 0, 4));
    }
}
