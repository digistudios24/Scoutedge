<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * CareerBaseline — per-player multi-season baseline for the sport-specific
 * volume stat the Daily Reads strip compares the current season against.
 *
 * ReadGeneratorService consumes this to build line 1 of each read:
 *   "{N} shots/g, career {N} — {tag}"  — compares `volumeCurrent` against
 * `volumeCareer`, and the delta drives the regression / outlier tag.
 *
 * Sport-specific volume semantics:
 *   · nhl  — shots per game
 *   · nfl  — targets per game (WR/TE) or carries per game (RB)
 *   · mlb  — HRs last 10 games vs season HRs (hot-vs-pace signal, not career)
 *   · nba  — field-goal attempts per game
 *
 * `volumeLabel` is a short display word the template inserts into line 1
 * ("shots", "targets", "carries", "HR", "FGA"). Keeps the generator pure
 * and lets each sport read naturally without a switch inside the templater.
 *
 * `gamesSample` is the games played in the career window the baseline was
 * derived from (null when the data source doesn't expose it). The generator
 * can gate on a minimum sample so a rookie's 2-game run never anchors a
 * read.
 *
 * All fields nullable so a brand-new player (rookies, trade adds, injured
 * off IR) collapses to a null read instead of mis-anchored prose.
 */
final class CareerBaseline implements Wireable
{
    public function __construct(
        public readonly string $sport,          // 'nhl' | 'nfl' | 'mlb' | 'nba'
        public readonly ?float $volumeCurrent,  // current-season per-game rate
        public readonly ?float $volumeCareer,   // career/multi-season per-game baseline
        public readonly ?string $volumeLabel,   // 'shots' | 'targets' | 'carries' | 'HR' | 'FGA'
        public readonly ?int $gamesSample = null,
    ) {}

    public function toLivewire(): array
    {
        return [
            'sport'          => $this->sport,
            'volumeCurrent'  => $this->volumeCurrent,
            'volumeCareer'   => $this->volumeCareer,
            'volumeLabel'    => $this->volumeLabel,
            'gamesSample'    => $this->gamesSample,
        ];
    }

    public static function fromLivewire($value): self
    {
        return new self(
            sport:         (string) ($value['sport'] ?? ''),
            volumeCurrent: isset($value['volumeCurrent']) ? (float) $value['volumeCurrent'] : null,
            volumeCareer:  isset($value['volumeCareer'])  ? (float) $value['volumeCareer']  : null,
            volumeLabel:   isset($value['volumeLabel'])   ? (string) $value['volumeLabel']  : null,
            gamesSample:   isset($value['gamesSample'])   ? (int) $value['gamesSample']    : null,
        );
    }
}
