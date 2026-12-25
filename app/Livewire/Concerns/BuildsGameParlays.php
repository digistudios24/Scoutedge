<?php

namespace App\Livewire\Concerns;

use App\Services\Picks\PickInsightService;
use App\Support\MoneylineMath;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;

/**
 * One-leg-per-game parlays shared by the owner's /today page and the
 * subscriber /pick page.
 *
 * The host component provides:
 *   - public string $sport          'NHL' / 'NFL'
 *   - parlayReady(): bool           whether parlays apply to the current view
 *   - parlaySourceSlate(): array    the slate the star/drawer indexes resolve against
 *   - a `watchedKeys` computed      "SPORT|player name" strings on the user's watchlist
 */
trait BuildsGameParlays
{
    abstract protected function parlayReady(): bool;

    /** @return array<int, array<string, mixed>> */
    abstract protected function parlaySourceSlate(): array;

    /**
     * Every game on the slate, each with its best and runner-up leg,
     * ranked by the strength of the best leg. This is the whole-slate pool
     * the ready-made parlays are drawn from. Games already under way stay
     * in the pool and are flagged with `started` so the view can label them.
     *
     * @return array{games: array<int, array{best: array<string, mixed>, alt: array<string, mixed>|null, started: bool}>, started: int}
     */
    #[Computed]
    public function parlayPool(): array
    {
        if (! $this->parlayReady()) {
            return ['games' => [], 'started' => 0];
        }

        $slate   = $this->parlaySourceSlate();
        $now     = CarbonImmutable::now(config('app.timezone'));
        $games   = [];
        $started = 0;
        foreach ($this->parlayRows() as $gi => $rows) {
            $isStarted = $this->gameStarted($slate[$gi] ?? [], $now);
            usort($rows, static fn ($a, $b) => $b['_value'] <=> $a['_value']);
            if ($rows !== []) {
                $started += $isStarted ? 1 : 0;
                $games[] = ['best' => $rows[0], 'alt' => $rows[1] ?? null, 'started' => $isStarted];
            }
        }
        usort($games, static fn ($a, $b) => $b['best']['_value'] <=> $a['best']['_value']);

        return ['games' => $games, 'started' => $started];
    }

    /**
     * Ready-made one-leg-per-game parlays: the games whose best leg is
     * strongest, one player each, at 3 and 4 legs. Each leg carries the
     * game's runner-up as a swap. Legs from different games are close to
     * independent, so the combined chance is the plain product.
     *
     * @return array<int, array{games: array<int, array<string, mixed>>, prob: float, fair: string}>
     */
    #[Computed]
    public function gameParlays(): array
    {
        $games = $this->parlayPool['games'];

        $out = [];
        foreach ([3, 4] as $n) {
            if (count($games) < $n) {
                continue;
            }
            $pick = array_slice($games, 0, $n);
            $prob = array_product(array_map(static fn ($g) => (float) $g['best']['insight']['prob'], $pick));
            $out[$n] = ['games' => $pick, 'prob' => $prob, 'fair' => MoneylineMath::probabilityToAmericanOdds(max(0.001, $prob))];
        }
        return $out;
    }

    /**
     * The user's own parlay: every starred pick on tonight's slate, with
     * the combined chance and a flag when two legs share a game.
     *
     * @return array{legs: array<int, array<string, mixed>>, prob: float, fair: string, same_game: bool}|null
     */
    #[Computed]
    public function mySlip(): ?array
    {
        if (! $this->parlayReady()) {
            return null;
        }
        $keys = array_flip($this->watchedKeys);
        $legs = [];
        foreach ($this->parlayRows() as $rows) {
            foreach ($rows as $r) {
                if (isset($keys[$this->sport.'|'.(string) ($r['name'] ?? '')])) {
                    $legs[] = $r;
                }
            }
        }
        if ($legs === []) {
            return ['legs' => [], 'prob' => 0.0, 'fair' => '', 'same_game' => false];
        }
        $prob = array_product(array_map(static fn ($r) => (float) $r['insight']['prob'], $legs));
        return [
            'legs'      => $legs,
            'prob'      => $prob,
            'fair'      => MoneylineMath::probabilityToAmericanOdds(max(0.001, min(0.999, $prob))),
            'same_game' => count(array_unique(array_column($legs, '_gameIndex'))) < count($legs),
        ];
    }

    /**
     * Slate players with an insight, grouped by game, carrying the indexes
     * the drawer (flat) and the watch star (game, player) resolve against.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    protected function parlayRows(): array
    {
        $out = [];
        $flat = 0;
        foreach ($this->parlaySourceSlate() as $gi => $game) {
            foreach (is_array($game['players'] ?? null) ? $game['players'] : [] as $pi => $p) {
                if (is_array($p) && is_array($p['insight'] ?? null)) {
                    $out[$gi][] = $p + [
                        '_flatIndex'   => $flat,
                        '_gameIndex'   => $gi,
                        '_playerIndex' => $pi,
                        '_matchup'     => ($game['away_team'] ?? '').' @ '.($game['home_team'] ?? ''),
                        '_gameTime'    => (string) ($game['game_time'] ?? ''),
                        '_value'       => PickInsightService::legValue($p),
                    ];
                }
                $flat++;
            }
        }
        return $out;
    }

    /** True once a game's puck drop / kickoff is in the past. */
    protected function gameStarted(array $game, CarbonImmutable $now): bool
    {
        $time = (string) ($game['game_time'] ?? '');
        $date = (string) ($game['game_date'] ?? '');
        if ($time === '' || $date === '') {
            return false;
        }
        try {
            return CarbonImmutable::parse("{$date} {$time}", config('app.timezone'))->lte($now);
        } catch (\Throwable) {
            return false;
        }
    }
}
