<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * EdgeRow — one pick on the /edges board, annotated with the market edge
 * calculation.
 *
 * The entire point of /edges is to answer "which of today's picks is most
 * mispriced?" rather than "which pick has the highest model score?". Both
 * questions have different winners: a 55-score player at +500 can carry
 * more actual value than a 70-score player at +200 when the model thinks
 * the first guy hits 22% of the time against a book that's paying like he
 * hits 16.6%. EdgeRow is the structured snapshot that lets the view sort,
 * filter and render that comparison in one glance.
 *
 * Shape is sport-agnostic — MLB / NFL / NHL / NBA all flatten into the
 * same row — so the Blade only has one layout to maintain. Each row
 * carries the raw slate payload under `pick_payload` so a click can open
 * the pick's existing analysis drawer (future work; v1 only shows the
 * inline summary from this DTO's own fields).
 *
 * Implements Wireable so a Livewire component can hold a collection of
 * EdgeRows on a public property without Livewire refusing to serialize.
 *
 * A row with no book line yet (LineShoppingService couldn't resolve one
 * — common today, since the service only ships quick-link URLs and the
 * live-price hook is still being wired up) still renders: `edge_percentage_points`
 * and `kelly_stake_percent` collapse to null, the view dims the row and
 * tags it "No line". That path is the first-class graceful degradation
 * for every market the odds feed doesn't cover.
 */
final class EdgeRow implements Wireable
{
    /**
     * @param  array<string, mixed>  $pick_payload  The raw slate row this
     *     EdgeRow was derived from, so clicking the row can open the pick's
     *     full detail without a second DB / service hop.
     */
    public function __construct(
        public readonly string $sport,
        public readonly string $player_name,
        public readonly string $team,
        public readonly ?string $position,
        public readonly ?string $headshot,
        public readonly int $score,
        public readonly string $tier,
        public readonly string $market,
        public readonly float $model_probability,
        public readonly string $model_american_odds,
        public readonly ?string $best_book_name,
        public readonly ?int $best_book_american_odds,
        public readonly ?float $best_book_implied_probability,
        public readonly ?float $edge_percentage_points,
        public readonly ?float $kelly_stake_percent,
        public readonly array $pick_payload = [],
    ) {
    }

    /**
     * True when a book price was found and an edge could be computed. Rows
     * without a book line are still shown (dimmed) so the owner knows the
     * pick exists but the market data for it hasn't landed yet.
     */
    public function hasBookLine(): bool
    {
        return $this->best_book_american_odds !== null
            && $this->best_book_implied_probability !== null;
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'sport'                         => $this->sport,
            'player_name'                   => $this->player_name,
            'team'                          => $this->team,
            'position'                      => $this->position,
            'headshot'                      => $this->headshot,
            'score'                         => $this->score,
            'tier'                          => $this->tier,
            'market'                        => $this->market,
            'model_probability'             => $this->model_probability,
            'model_american_odds'           => $this->model_american_odds,
            'best_book_name'                => $this->best_book_name,
            'best_book_american_odds'       => $this->best_book_american_odds,
            'best_book_implied_probability' => $this->best_book_implied_probability,
            'edge_percentage_points'        => $this->edge_percentage_points,
            'kelly_stake_percent'           => $this->kelly_stake_percent,
            'pick_payload'                  => $this->pick_payload,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $bestOdds   = $v['best_book_american_odds'] ?? null;
        $bestImp    = $v['best_book_implied_probability'] ?? null;
        $edge       = $v['edge_percentage_points'] ?? null;
        $kelly      = $v['kelly_stake_percent'] ?? null;

        return new self(
            sport:                         (string) ($v['sport'] ?? ''),
            player_name:                   (string) ($v['player_name'] ?? ''),
            team:                          (string) ($v['team'] ?? ''),
            position:                      isset($v['position']) && $v['position'] !== null ? (string) $v['position'] : null,
            headshot:                      isset($v['headshot']) && $v['headshot'] !== null ? (string) $v['headshot'] : null,
            score:                         (int) ($v['score'] ?? 0),
            tier:                          (string) ($v['tier'] ?? 'avoid'),
            market:                        (string) ($v['market'] ?? ''),
            model_probability:             (float) ($v['model_probability'] ?? 0.0),
            model_american_odds:           (string) ($v['model_american_odds'] ?? '+100'),
            best_book_name:                isset($v['best_book_name']) && $v['best_book_name'] !== null ? (string) $v['best_book_name'] : null,
            best_book_american_odds:       $bestOdds === null ? null : (int) $bestOdds,
            best_book_implied_probability: $bestImp === null ? null : (float) $bestImp,
            edge_percentage_points:        $edge === null ? null : (float) $edge,
            kelly_stake_percent:           $kelly === null ? null : (float) $kelly,
            pick_payload:                  is_array($v['pick_payload'] ?? null) ? $v['pick_payload'] : [],
        );
    }
}
